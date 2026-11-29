<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class VkPublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const API = 'https://api.vk.ru/method/';
    private const TOKEN = 'https://id.vk.ru/oauth2/auth';

    public function test_vk_binds_pkce_and_refresh_to_the_device_and_retries_wall_rate_limits_without_reuploading(): void
    {
        $this->freezeSecond();
        $this->configure();
        $upload = 'https://pu.vk.com/fixture';
        Http::fake($this->oauthFixtures() + [
            self::API.'photos.getWallUploadServer' => Http::response(['response' => ['upload_url' => $upload]]),
            $upload => Http::response(['photo' => 'uploaded', 'server' => 234, 'hash' => 'fixture-hash']),
            self::API.'photos.saveWallPhoto' => Http::response(['response' => [['id' => 456, 'owner_id' => 123]]]),
            self::API.'wall.post' => Http::sequence()
                ->push(['error' => ['error_code' => 6]])
                ->push(['response' => ['post_id' => 789]]),
        ]);
        $owner = $this->account();
        $params = $this->authorize($owner);
        $channel = $this->connect($owner, $params);
        Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'fixture-code' && $request['device_id'] === 'device-1'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);
        $image = $this->upload($owner);
        $post = $this->postJson('/api/posts', $this->payload($channel, 'schedule', $image) + ['date' => now()->addHours(2)->toISOString()], $owner)
            ->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');

        $this->travel(3)->hours();
        $scheduler = app(ScheduledPublishing::class);
        $this->assertSame('retry', $scheduler->run($post));
        $this->assertNull(Post::findOrFail($post)->provider_write_started_at);
        $this->travel(2)->minutes();
        $this->assertSame('published', $scheduler->run($post));
        $this->assertDatabaseHas('posts', ['id' => $post, 'release_id' => '789', 'release_url' => 'https://vk.com/wall123_789']);
        Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN && $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === 'refresh' && $request['device_id'] === 'device-1');
        $connection = SocialConnection::findOrFail($channel);
        $this->assertSame(['token' => 'rotated', 'device_id' => 'device-1'], json_decode($connection->refresh_token, true));
        $this->assertStringNotContainsString('rotated', $connection->getRawOriginal('refresh_token'));
        Http::assertSent(fn (Request $request) => $request->url() === $upload && $request->hasFile('photo') && ! $request->hasHeader('Authorization'));
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === $upload));
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'wall.post'
            && $request['access_token'] === 'renewed' && $request['owner_id'] === '123'
            && $request['attachments'] === 'photo123_456' && $request['message'] === 'Wall update');
    }

    public function test_vk_rejects_unknown_photo_hosts_and_guards_a_wall_write_without_a_receipt(): void
    {
        $this->configure();
        Http::fake($this->oauthFixtures() + [
            self::API.'photos.getWallUploadServer' => Http::response(['response' => ['upload_url' => 'https://pu.vk.com.example.test/upload']]),
            self::API.'wall.post' => Http::response(['response' => []]),
        ]);
        $owner = $this->account();
        $channel = $this->connect($owner, $this->authorize($owner));
        $this->postJson('/api/posts', $this->payload($channel, 'now', $this->upload($owner)), $owner)
            ->assertStatus(502)->assertJsonPath('message', 'VK did not return a recognized HTTPS photo upload server.');
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'wall.post'
            || $request->url() === 'https://pu.vk.com.example.test/upload');
        $payload = $this->payload($channel, 'now');
        $payload['posts'][0]['group'] = 'missing-wall-receipt';
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'VK did not return a usable wall post receipt.');
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Check VK for this post before sending it again.');
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::API.'wall.post'));
    }

    private function configure(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.vk_id' => '1001']);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function oauthFixtures(): array
    {
        return [
            self::TOKEN => fn (Request $request) => Http::response([
                'access_token' => $request['grant_type'] === 'refresh_token' ? 'renewed' : 'original',
                'refresh_token' => $request['grant_type'] === 'refresh_token' ? 'rotated' : 'refresh',
                'expires_in' => 3600, 'state' => $request['state'],
            ]),
            'https://id.vk.ru/oauth2/user_info' => Http::response(['user' => ['user_id' => 123, 'first_name' => 'VK', 'last_name' => 'Fixture']]),
        ];
    }

    private function account(): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => 'vk@example.test', 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function authorize(array $owner): array
    {
        $url = $this->getJson('/api/integrations/social/vk', $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/vk', $params['redirect_uri']);

        return $params;
    }

    private function connect(array $owner, array $params): string
    {
        return $this->postJson('/api/integrations/social-connect/vk', ['state' => $params['state'], 'code' => 'fixture-code&&&&device-1'], $owner)
            ->assertOk()->json('id');
    }

    private function upload(array $owner): string
    {
        return $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('vk.png')])
            ->assertCreated()->json('id');
    }

    private function payload(string $channel, string $type, ?string $image = null): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => '<p>Wall update</p>', 'image' => $image ? [['id' => $image]] : []]],
        ]]];
    }
}

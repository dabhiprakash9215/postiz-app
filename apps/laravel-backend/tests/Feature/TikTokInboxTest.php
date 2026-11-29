<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class TikTokInboxTest extends TestCase
{
    use DatabaseTransactions;

    private const API = 'https://open.tiktokapis.com/v2/';
    private const INIT = self::API.'post/publish/inbox/video/init/';
    private const STATUS = self::API.'post/publish/status/fetch/';
    private const PUBLISH_ID = 'v_inbox_file~v2.123456789';

    public function test_scheduled_video_reconciles_delivery_without_publishing_or_uploading_twice(): void
    {
        $this->freezeSecond();
        $this->configure();
        $upload = 'https://open-upload.tiktokapis.com/video/?upload_id=123&upload_token=fixture';
        $received = null;
        Http::fake($this->oauthFixtures() + [
            self::INIT => Http::response($this->apiResult(['publish_id' => self::PUBLISH_ID, 'upload_url' => $upload])),
            $upload => function (Request $request) use (&$received) {
                $received = [$request->body(), $request->header('Content-Range')[0], $request->hasHeader('Authorization')];

                return Http::response('', 201);
            },
            self::STATUS => Http::sequence()->push($this->apiResult(['status' => 'PROCESSING_UPLOAD', 'uploaded_bytes' => 0]))
                ->push($this->apiResult(['status' => 'SEND_TO_USER_INBOX'])),
            self::API.'oauth/revoke/' => Http::response(),
        ]);
        $owner = $this->account();
        $channel = $this->connect($owner);
        [$video, $bytes] = $this->video($owner);
        $payload = $this->payload($channel, $video, 'schedule') + ['date' => now()->addHours(2)->toISOString()];
        unset($payload['posts'][0]['settings']);
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable();
        $payload['posts'][0]['settings'] = ['inboxConsent' => true];
        $postId = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(3)->hours();
        $scheduler = app(ScheduledPublishing::class);
        $this->assertSame('retry', $scheduler->run($postId));
        $this->assertSame([$bytes, 'bytes 0-'.(strlen($bytes) - 1).'/'.strlen($bytes), false], $received);
        $post = Post::findOrFail($postId);
        $this->assertTrue($post->provider_upload_session['uploaded']);
        $this->assertStringNotContainsString($upload, $post->getRawOriginal('provider_upload_session'));
        $this->travel(2)->minutes();
        $this->assertSame('published', $scheduler->run($postId));
        $this->assertDatabaseHas('posts', [
            'id' => $postId, 'state' => 'INBOX_DELIVERED', 'published_at' => null,
            'release_id' => self::PUBLISH_ID, 'release_url' => null, 'provider_upload_session' => null,
        ]);
        $post->refresh();
        $payload['type'] = 'now';
        $payload['posts'][0]['group'] = $post->group_key;
        $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'INBOX_DELIVERED');
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::INIT));
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === $upload));
        Http::assertSent(fn (Request $request) => $request->url() === self::INIT
            && $request->hasHeader('Authorization', 'Bearer renewed') && $request['source_info'] === [
                'source' => 'FILE_UPLOAD', 'video_size' => strlen($bytes), 'chunk_size' => strlen($bytes), 'total_chunk_count' => 1,
            ]);
        $this->deleteJson('/api/integrations', ['id' => $channel], $owner)->assertOk()->assertJsonPath('providerRevoked', true);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'oauth/revoke/' && $request['token'] === 'renewed');
    }

    public function test_tiktok_rejects_direct_post_settings_and_untrusted_upload_urls(): void
    {
        $this->configure();
        $url = 'https://open-upload.tiktokapis.com.fixture.test/video/?upload_id=123';
        Http::fake($this->oauthFixtures() + [self::INIT => Http::response($this->apiResult([
            'publish_id' => self::PUBLISH_ID, 'upload_url' => $url,
        ]))]);
        $owner = $this->account();
        $channel = $this->connect($owner);
        [$video] = $this->video($owner);
        $payload = $this->payload($channel, $video, 'now');
        $payload['posts'][0]['settings']['content_posting_method'] = 'DIRECT_POST';
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable();
        unset($payload['posts'][0]['settings']['content_posting_method']);
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'TikTok did not return a recognized video upload host.');
        Http::assertNotSent(fn (Request $request) => $request->url() === $url);
    }

    private function configure(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.tiktok_client_id' => 'key', 'postiz.tiktok_client_secret' => 'secret']);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function oauthFixtures(): array
    {
        return [
            self::API.'oauth/token/' => Http::sequence()
                ->push(['access_token' => 'original', 'refresh_token' => 'refresh', 'expires_in' => 3600])
                ->push(['access_token' => 'renewed', 'refresh_token' => 'rotated', 'expires_in' => 3600]),
            self::API.'user/info/?*' => Http::response($this->apiResult(['user' => ['open_id' => 'tiktok-account', 'display_name' => 'Creator']])),
        ];
    }

    private function apiResult(array $data): array
    {
        return ['data' => $data, 'error' => ['code' => 'ok']];
    }

    private function account(): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => 'tiktok@example.test', 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function connect(array $owner): string
    {
        $url = $this->getJson('/api/integrations/social/tiktok', $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/tiktok', $params['redirect_uri']);
        $this->assertSame('user.info.basic,video.upload', $params['scope']);

        return $this->postJson('/api/integrations/social-connect/tiktok', ['state' => $params['state'], 'code' => 'oauth-code'], $owner)
            ->assertOk()->json('id');
    }

    private function video(array $owner): array
    {
        $bytes = pack('N', 24).'ftypmp42'.pack('N', 0).'mp42isom'.pack('N', 8).'mdat';
        $fixture = UploadedFile::fake()->createWithContent('fixture.mp4', $bytes);
        $upload = new UploadedFile($fixture->getPathname(), 'fixture.mp4', 'video/mp4', null, true);
        $id = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => $upload])->assertCreated()->json('id');

        return [$id, $bytes];
    }

    private function payload(string $channel, string $video, string $type): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => ['inboxConsent' => true],
            'value' => [['image' => [['id' => $video]]]],
        ]]];
    }
}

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

class DirectChannelPublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const DISCORD = 'https://discord.com/api/v10/webhooks/100000000000000001/telegram-test-is-not-a-discord-token';

    private const TELEGRAM_TOKEN = '123456:integration-test-token-abcdef';

    public function test_discord_connect_is_scoped_and_publishes_a_message_with_an_image(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake([
            self::DISCORD => Http::response($this->webhook()),
            self::DISCORD.'?wait=true' => Http::response(['id' => '100000000000000004', 'channel_id' => '100000000000000003']),
        ]);
        $owner = $this->account('discord@example.test');
        $other = $this->account('outsider@example.test');
        $this->getJson('/api/integrations', $owner)->assertOk()->assertJsonFragment(['identifier' => 'discord']);
        $state = $this->getJson('/api/integrations/social/discord', $owner)->assertOk()->json('url');
        $this->postJson('/api/integrations/social-connect/discord', ['state' => $state, 'webhook' => 'https://example.test'], $owner)->assertUnprocessable();
        $credentials = ['state' => $state, 'webhook' => self::DISCORD];
        $this->postJson('/api/integrations/social-connect/discord', $credentials, $other)->assertBadRequest();
        Http::assertNothingSent();
        $id = $this->postJson('/api/integrations/social-connect/discord', $credentials, $owner)->assertOk()->json('id');
        $this->postJson('/api/integrations/social-connect/discord', $credentials, $owner)->assertBadRequest();
        $this->getJson('/api/integrations/list', $owner)->assertOk()->assertJsonPath('integrations.0.fixedPublishChannel', true)->assertJsonMissingPath('integrations.0.access_token');
        $connection = SocialConnection::findOrFail($id);
        $this->assertNotSame($connection->access_token, $connection->getRawOriginal('access_token'));

        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('discord.png')])->assertCreated()->json('id');
        $payload = $this->postPayload($id, 'now', [$image]);
        $this->postJson('/api/posts', $payload, $owner)->assertOk()
            ->assertJsonPath('0.state', 'PUBLISHED')
            ->assertJsonPath('0.releaseURL', 'https://discord.com/channels/100000000000000002/100000000000000003/100000000000000004');
        Http::assertSent(fn (Request $request) => $request->url() === self::DISCORD.'?wait=true'
            && str_contains($request->body(), 'payload_json') && str_contains($request->body(), 'files[0]'));
        $scheduled = $this->postPayload($id, 'schedule') + ['date' => now()->addMinute()->toISOString()];
        $scheduled['posts'][0]['group'] = 'DisconnectBeforePublish';
        $queued = $this->postJson('/api/posts', $scheduled, $owner)->assertOk()->json('0.id');
        $this->deleteJson('/api/integrations', ['id' => $id], $owner)->assertOk();
        $this->assertDatabaseHas('social_connections', ['id' => $id, 'access_token' => null, 'disabled' => true]);
        $this->travel(2)->minutes();
        $this->assertSame('failed', app(ScheduledPublishing::class)->run($queued));
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public function test_telegram_schedules_an_album_and_retries_a_definitive_rate_limit(): void
    {
        $this->freezeTime();
        Storage::fake('local');
        $base = 'https://api.telegram.org/bot'.self::TELEGRAM_TOKEN.'/';
        Http::preventStrayRequests();
        Http::fake([
            $base.'getChat' => Http::response(['ok' => true, 'result' => ['id' => -1001234567890, 'type' => 'channel', 'title' => 'News']]),
            $base.'getMe' => Http::response(['ok' => true, 'result' => ['id' => 123456]]),
            $base.'getChatMember' => Http::response(['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]]),
            $base.'sendMediaGroup' => Http::sequence()
                ->push(['ok' => false, 'parameters' => ['retry_after' => 120]], 429)
                ->push(['ok' => true, 'result' => [['message_id' => 81, 'chat' => ['username' => 'example_news']]]]),
        ]);
        $owner = $this->account('telegram@example.test');
        $state = $this->getJson('/api/integrations/social/telegram', $owner)->assertOk()->json('url');
        $id = $this->postJson('/api/integrations/social-connect/telegram', ['state' => $state, 'chat' => '@example_news', 'token' => self::TELEGRAM_TOKEN], $owner)->assertOk()->json('id');
        $images = [];
        foreach (['one.png', 'two.png'] as $filename) {
            $images[] = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image($filename)])->assertCreated()->json('id');
        }
        $payload = $this->postPayload($id, 'schedule', $images) + ['date' => now()->addMinute()->toISOString()];
        $post = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(2)->minutes();
        $worker = app(ScheduledPublishing::class);
        $this->assertSame('retry', $worker->run($post));
        $this->assertDatabaseHas('posts', ['id' => $post, 'state' => 'QUEUE', 'provider_write_started_at' => null]);
        $this->travel(3)->minutes();
        $this->assertSame('published', $worker->run($post));
        $this->assertDatabaseHas('posts', ['id' => $post, 'state' => 'PUBLISHED', 'release_url' => 'https://t.me/example_news/81']);
        Http::assertSent(function (Request $request) use ($base): bool {
            if ($request->url() !== $base.'sendMediaGroup' || ! $request->hasFile('image1')) {
                return false;
            }

            $media = collect($request->data())->firstWhere('name', 'media');

            return json_decode($media['contents'] ?? '', true)[1]['media'] === 'attach://image1';
        });
    }

    public function test_slack_stages_a_private_local_image_and_shares_it_to_the_connected_channel(): void
    {
        Storage::fake('local');
        $url = 'https://files.slack.com/upload/v1/staged-image';
        Http::preventStrayRequests();
        Http::fake([
            'https://slack.com/api/conversations.info?*' => Http::response(['ok' => true, 'channel' => ['id' => 'C123456', 'name' => 'updates', 'is_member' => true]]),
            'https://slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => true, 'upload_url' => $url, 'file_id' => 'F123456']),
            $url => Http::response('OK'),
            'https://slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true, 'files' => [['id' => 'F123456', 'permalink' => 'https://example.slack.com/files/U123/F123456/image.png']]]),
        ]);
        $owner = $this->account('slack@example.test');
        $state = $this->getJson('/api/integrations/social/slack', $owner)->assertOk()->json('url');
        $id = $this->postJson('/api/integrations/social-connect/slack', [
            'state' => $state, 'channel' => 'C123456', 'token' => 'xoxb-test-example-slack-token',
        ], $owner)->assertOk()->json('id');
        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('slack.png')])->assertCreated()->json('id');
        $this->postJson('/api/posts', $this->postPayload($id, 'now', [$image]), $owner)->assertOk()
            ->assertJsonPath('0.state', 'PUBLISHED')->assertJsonPath('0.releaseId', 'F123456');
        Http::assertSent(fn (Request $request) => $request->url() === $url && ! $request->hasHeader('Authorization'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'files.completeUploadExternal') && $request['channel_id'] === 'C123456');
    }

    public function test_uncertain_discord_writes_are_never_repeated(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::DISCORD => Http::response($this->webhook()), self::DISCORD.'?wait=true' => Http::response([], 503)]);
        $owner = $this->account('uncertain@example.test');
        $state = $this->getJson('/api/integrations/social/discord', $owner)->assertOk()->json('url');
        $id = $this->postJson('/api/integrations/social-connect/discord', ['state' => $state, 'webhook' => self::DISCORD], $owner)->assertOk()->json('id');
        $payload = $this->postPayload($id, 'now');
        $failed = $this->postJson('/api/posts', $payload, $owner)->assertStatus(502);
        $this->assertNotNull(Post::findOrFail($failed->json('id'))->provider_write_started_at);
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    private function webhook(): array
    {
        return ['id' => '100000000000000001', 'type' => 1, 'guild_id' => '100000000000000002', 'channel_id' => '100000000000000003', 'name' => 'Test Discord'];
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Direct channel test', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function postPayload(string $channel, string $type, array $images = []): array
    {
        return ['type' => $type, 'posts' => [[
            'group' => 'DirectExample', 'integration' => ['id' => $channel],
            'value' => [['content' => 'A publishing fixture', 'image' => array_map(fn ($id) => ['id' => $id], $images)]],
        ]]];
    }
}

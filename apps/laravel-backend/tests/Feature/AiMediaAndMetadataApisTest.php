<?php

namespace Tests\Feature;

use App\Models\AiActionLog;
use App\Models\AiConversation;
use App\Models\Clipping;
use App\Models\SocialConnection;
use App\Models\User;
use App\Orchestration\SafeUrl;
use App\Services\Media\Credits;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

class AiMediaAndMetadataApisTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        $this->app->instance(SafeUrl::class, new class extends SafeUrl
        {
            protected function lookup(string $host): array
            {
                return match ($host) {
                    'cdn.reelfarm.test', 'www.youtube.com', 'youtube.com' => ['93.184.216.34'],
                    'internal.local' => ['127.0.0.1'],
                    default => [],
                };
            }
        });
    }

    public function test_copilot_credits_connections_chat_threads_and_action_lifecycle(): void
    {
        config()->set('ai.encryption_key', base64_encode(str_repeat('k', 32)));
        config()->set('postiz.ai_image_credits', 25);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'OK']]],
                ]],
            ], 200),
            'https://generativelanguage.googleapis.com/v1beta/models/*:streamGenerateContent*' => Http::response(
                'data: '.json_encode([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => 'Launch hook idea: show the before/after delta in 5 seconds.']]],
                        'finishReason' => 'STOP',
                    ]],
                ])."\n\n",
                200,
                ['Content-Type' => 'text/event-stream'],
            ),
            'https://generativelanguage.googleapis.com/v1beta/models*' => Http::response([
                'models' => [[
                    'name' => 'models/gemini-2.5-flash',
                    'displayName' => 'Gemini 2.5 Flash',
                    'supportedGenerationMethods' => ['generateContent'],
                ]],
            ], 200),
        ]);

        [$auth, $org] = $this->account('copilot-owner@example.test');
        $user = User::query()->where('email', 'copilot-owner@example.test')->firstOrFail();

        $this->getJson('/api/copilot/credits?type=ai_images', $auth)
            ->assertOk()
            ->assertJsonPath('credits', 25);

        $this->postJson('/api/copilot/connections/api-key', [
            'apiKey' => 'AIzaFakeTestKeyForCopilotSpec123456',
            'model' => 'gemini-2.5-flash',
        ], $auth)->assertOk()->assertJsonPath('connection.auth_type', 'api_key');

        $this->getJson('/api/copilot/connections', $auth)
            ->assertOk()
            ->assertJsonCount(1, 'connections');

        $chat = $this->postJson('/api/copilot/chat', [
            'message' => 'Give me a launch hook.',
            'stream' => false,
        ], $auth)->assertOk();

        $threadId = $chat->json('conversationId');
        $this->assertNotEmpty($threadId);
        $this->assertStringContainsString('Launch hook idea', json_encode($chat->json('events')));

        $this->getJson('/api/copilot/list', $auth)
            ->assertOk()
            ->assertJsonPath('threads.0.id', $threadId);

        $this->getJson('/api/copilot/'.$threadId.'/list', $auth)
            ->assertOk()
            ->assertJsonCount(2, 'messages');

        $conversation = AiConversation::query()->findOrFail($threadId);
        $action = AiActionLog::query()->create([
            'conversation_id' => $conversation->id,
            'user_id' => $user->id,
            'organization_id' => $org,
            'tool' => 'create_post_draft',
            'arguments' => ['content' => 'Scheduled launch'],
            'arguments_hash' => hash('sha256', json_encode(['content' => 'Scheduled launch'])),
            'status' => AiActionLog::PENDING,
            'requires_confirmation' => true,
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->postJson('/api/copilot/actions/'.$action->id.'/cancel', [], $auth)
            ->assertOk()
            ->assertJsonPath('action.status', 'cancelled');
    }

    public function test_clipping_and_media_generation_and_upload_widget(): void
    {
        config()->set('postiz.ai_image_credits', 25);
        config()->set('postiz.openai_api_key', 'sk-test-openai');
        config()->set('postiz.fal_key', 'fal-test-key');
        config()->set('postiz.elevenlabs_api_key', 'el-test-key');
        config()->set('postiz.runpod_api_key', 'rp-test-key');
        config()->set('postiz.runpod_endpoint_id', 'rp-endpoint-1');
        config()->set('postiz.cloudflare_account_id', 'cf-account');
        config()->set('postiz.cloudflare_access_key', 'cf-access');
        config()->set('postiz.cloudflare_secret_access_key', 'cf-secret');
        config()->set('postiz.cloudflare_bucketname', 'postiz-test');
        config()->set('postiz.cloudflare_endpoint', 'https://r2.example.test');
        config()->set('postiz.cloudflare_bucket_url', 'https://cdn.r2.example.test/bucket');
        Storage::fake('local');

        $pngBase64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Minimalist product studio shot, soft rim lighting']]],
            ], 200),
            'https://api.openai.com/v1/images/generations' => Http::response([
                'data' => [['b64_json' => $pngBase64]],
            ], 200),
            'https://api.elevenlabs.io/v2/voices*' => Http::response([
                'voices' => [['voice_id' => 'voice-1', 'name' => 'Rachel']],
            ], 200),
            'https://www.youtube.com/oembed*' => Http::response([
                'title' => 'How to Ship Fast',
                'thumbnail_url' => 'https://img.youtube.com/vi/abc/hqdefault.jpg',
            ], 200),
        ]);

        [$auth, $org] = $this->account('media-owner@example.test');

        $this->getJson('/api/media/video-options', $auth)
            ->assertOk()
            ->assertJsonFragment(['identifier' => 'image-text-slides']);

        $this->getJson('/api/media/generate-video/image-text-slides/allowed', $auth)
            ->assertOk()
            ->assertJsonPath('allowed', true);

        $this->postJson('/api/media/video/function', [
            'identifier' => 'image-text-slides',
            'functionName' => 'loadVoices',
        ], $auth)->assertOk()->assertJsonFragment(['name' => 'Rachel']);

        $this->postJson('/api/media/generate-image', [
            'prompt' => 'Product launch teaser',
        ], $auth)->assertOk()->assertJsonStructure(['output']);

        $this->postJson('/api/media/generate-image-with-prompt', [
            'prompt' => 'Product launch teaser',
        ], $auth)->assertCreated()->assertJsonStructure(['id', 'path']);

        $this->assertSame(23, app(Credits::class)->balance($org, Credits::AI_IMAGES));

        $saved = $this->postJson('/api/media/save-media', [
            'name' => 'generated-clip.png',
            'originalName' => 'Generated Clip.png',
        ], $auth)->assertCreated();
        $savedId = $saved->json('id');

        $this->get('/api/media/'.$savedId.'/file', $auth)
            ->assertRedirect('https://cdn.r2.example.test/bucket/generated-clip.png');

        $session = $this->postJson('/api/media/widget-session', [], $auth)
            ->assertCreated();
        $ticket = $session->json('ticket');

        $this->post('/api/media-widget/upload?ticket='.urlencode($ticket), [
            'file' => UploadedFile::fake()->image('widget.png', 200, 200),
        ])->assertCreated();

        $this->getJson('/api/media-widget/status?ticket='.urlencode($ticket))
            ->assertOk()
            ->assertJsonCount(1);

        $clipping = Clipping::query()->create([
            'organization_id' => $org,
            'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'status' => 'completed',
            'title' => 'Demo Clip',
            'integrations' => [],
        ]);
        $clipping->clips()->create([
            'title' => 'Clip 1',
            'content' => 'First 30s',
            'start' => 0,
            'end' => 30,
            'status' => 'completed',
        ]);

        $this->getJson('/api/clipping', $auth)
            ->assertOk()
            ->assertJsonPath('clippings.0.id', $clipping->id);

        $this->getJson('/api/clipping/'.$clipping->id, $auth)
            ->assertOk()
            ->assertJsonCount(1, 'clips');

        $this->getJson('/api/clipping-widget/status?clippingId='.$clipping->id, $auth)
            ->assertOk()
            ->assertJsonPath('status', 'completed');
    }

    public function test_tags_sets_signatures_announcements_shortlink_and_third_party(): void
    {
        Storage::fake('local');
        Http::fake([
            'https://api.heygen.com/v1/user/me' => Http::response([
                'data' => ['username' => 'heygen-creator', 'first_name' => 'Ava', 'last_name' => 'Studio'],
            ], 200),
            'https://api.heygen.com/v2/voices' => Http::response(['data' => ['voices' => [['voice_id' => 'v1', 'name' => 'Ava']]]], 200),
            'https://api.heygen.com/v2/avatars' => Http::response(['data' => ['avatars' => [['avatar_id' => 'a1', 'avatar_name' => 'Studio']]]], 200),
            'https://api.heygen.com/v2/video/generate' => Http::response(['data' => ['video_id' => 'hg-video-1']], 200),
            'https://cdn.reelfarm.test/video-1.mp4' => Http::response('fake-mp4-bytes', 200, ['Content-Type' => 'video/mp4']),
            'https://reel.farm/api/v1/videos*' => Http::response(['videos' => []], 200),
        ]);

        [$auth, $org] = $this->account('meta-owner@example.test');
        $user = User::query()->where('email', 'meta-owner@example.test')->firstOrFail();
        $user->forceFill(['is_super_admin' => true])->save();

        // Tags CRUD & Post attachment
        $tag = $this->postJson('/api/posts/tags', [
            'name' => 'Product Launch',
            'color' => '#2563EB',
        ], $auth)->assertCreated();
        $tagId = $tag->json('id');

        $this->putJson('/api/posts/tags/'.$tagId, [
            'name' => 'Launch Q4',
            'color' => '#1D4ED8',
        ], $auth)->assertOk()->assertJsonPath('name', 'Launch Q4');

        $channel = SocialConnection::query()->create([
            'organization_id' => $org,
            'provider' => 'telegram',
            'account_id' => '-100999888',
            'handle' => '-100999888',
            'access_token' => '123456:fake-telegram-token',
            'disabled' => false,
            'refresh_needed' => false,
            'credential_version' => (string) Str::uuid(),
        ]);

        $savedPost = $this->postJson('/api/posts', [
            'type' => 'draft',
            'date' => now()->addDay()->toISOString(),
            'tags' => [['value' => $tagId, 'label' => 'Launch Q4']],
            'posts' => [[
                'integration' => ['id' => $channel->id],
                'value' => [['content' => 'Tagged announcement post', 'image' => []]],
                'settings' => ['__type' => 'telegram'],
            ]],
        ], $auth)->assertOk();
        $postId = $savedPost->json('0.id');

        $this->getJson('/api/posts/'.$postId, $auth)
            ->assertOk()
            ->assertJsonPath('posts.0.tags.0.tag.id', $tagId);

        // Shortlink settings + detection
        config()->set('postiz.shortlink_domain', 'short.postiz.example');
        $this->postJson('/api/settings/shortlink', ['shortlink' => 'ASK'], $auth)
            ->assertOk()->assertJsonPath('shortlink', 'ASK');
        $this->getJson('/api/settings/shortlink', $auth)
            ->assertOk()->assertJsonPath('shortlink', 'ASK');
        $this->postJson('/api/posts/should-shortlink', [
            'messages' => ['Check out https://postiz.com/launch today!'],
        ], $auth)->assertOk()->assertJsonPath('ask', true);

        // Sets CRUD
        $set = $this->postJson('/api/sets', [
            'name' => 'Weekly Bundle',
            'content' => '{"posts":[]}',
        ], $auth)->assertCreated();
        $setId = $set->json('id');

        $this->putJson('/api/sets', [
            'id' => $setId,
            'name' => 'Updated Bundle',
            'content' => '{"posts":[1]}',
        ], $auth)->assertOk()->assertJsonPath('name', 'Updated Bundle');

        $this->deleteJson('/api/sets/'.$setId, [], $auth)->assertOk();

        // Signatures CRUD & default
        $sig = $this->postJson('/api/signatures', [
            'content' => 'Best regards, Postiz',
            'autoAdd' => true,
        ], $auth)->assertCreated();
        $sigId = $sig->json('id');

        $this->getJson('/api/signatures/default', $auth)
            ->assertOk()->assertJsonPath('id', $sigId);
        $this->putJson('/api/signatures/'.$sigId, [
            'content' => 'Cheers, Postiz',
            'autoAdd' => false,
        ], $auth)->assertOk()->assertJsonPath('autoAdd', false);
        $this->deleteJson('/api/signatures/'.$sigId, [], $auth)->assertOk();

        // Announcements CRUD
        $ann = $this->postJson('/api/announcements', [
            'title' => 'Laravel Parity Live',
            'description' => 'All routes served directly by Laravel.',
            'color' => 'INFO',
        ], $auth)->assertCreated();
        $this->getJson('/api/announcements', $auth)
            ->assertOk()->assertJsonCount(1);
        $this->deleteJson('/api/announcements/'.$ann->json('id'), [], $auth)
            ->assertOk();

        // ThirdParty: HeyGen + ReelFarm
        $this->getJson('/api/third-party/list', $auth)
            ->assertOk()
            ->assertJsonFragment(['identifier' => 'heygen']);

        $heygen = $this->postJson('/api/third-party/heygen', [
            'api' => 'hg-secret-key',
        ], $auth)->assertOk();
        $heygenId = $heygen->json('id');

        $this->postJson('/api/third-party/function/'.$heygenId.'/voices', [], $auth)
            ->assertOk()
            ->assertJsonFragment(['voice_id' => 'v1']);

        $this->postJson('/api/third-party/'.$heygenId.'/submit', [
            'avatar' => 'a1',
            'voice' => 'v1',
            'text' => 'Welcome to Postiz.',
        ], $auth)->assertOk()->assertJsonPath('videoId', 'hg-video-1');

        $reelfarm = $this->postJson('/api/third-party/reelfarm', [
            'api' => 'rf-secret-key',
        ], $auth)->assertOk();
        $rfId = $reelfarm->json('id');

        $this->postJson('/api/third-party/'.$rfId.'/import', [
            'items' => [['url' => 'https://internal.local/secret.mp4', 'name' => 'ssrf.mp4']],
        ], $auth)->assertStatus(422);

        $this->postJson('/api/third-party/'.$rfId.'/import', [
            'items' => [['url' => 'https://cdn.reelfarm.test/video-1.mp4', 'name' => 'reel.mp4']],
        ], $auth)->assertOk()->assertJsonPath('0.name', fn (string $name) => str_ends_with($name, '.mp4'));

        $this->deleteJson('/api/third-party/'.$heygenId, [], $auth)->assertOk();
    }

    /** @return array{0: array<string, string>, 1: string} */
    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'AI Metadata Workspace', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();
        $org = User::query()->where('email', $email)->firstOrFail()->activeMemberships()->firstOrFail()->organization_id;

        return [['auth' => $response->getCookie('auth', false)->getValue()], $org];
    }
}

<?php

namespace Tests\Feature;

use App\Models\AutoPost;
use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Models\User;
use App\Models\Webhook;
use App\Orchestration\SafeUrl;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CoreComposerAndOrchestratorApisTest extends TestCase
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
                    'hooks.example.test', 'feeds.example.test' => ['93.184.216.34'],
                    'private.example.test' => ['127.0.0.1'],
                    default => [],
                };
            }
        });
    }

    public function test_multi_channel_posts_validate_save_load_siblings_and_publish(): void
    {
        $telegramBase = 'https://api.telegram.org/bot123456:multi-test-token-abcdefghijkl/';
        $discordWebhook = 'https://discord.com/api/v10/webhooks/123456789012345678/'.str_repeat('a', 40);
        Http::fake([
            $telegramBase.'sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 77]]),
            $discordWebhook.'*' => Http::response([
                'id' => '999000111222333444',
                'channel_id' => '888000111222333444',
                'guild_id' => '777000111222333444',
            ], 200),
        ]);

        [$owner, $org] = $this->account('multi-owner@example.test');
        $telegram = $this->channel($org, 'telegram', '-1001234567890', ['access_token' => '123456:multi-test-token-abcdefghijkl']);
        $discord = $this->channel($org, 'discord', '123456789012345678', [
            'access_token' => str_repeat('a', 40),
            'provider_data' => ['guild_id' => '777000111222333444'],
        ]);

        $payload = [
            'type' => 'draft',
            'posts' => [
                ['integration' => ['id' => $telegram->id], 'group' => 'TelegramDraft', 'value' => [['content' => 'Hello Telegram']]],
                ['integration' => ['id' => $discord->id], 'group' => 'DiscordDraft', 'value' => [['content' => 'Hello Discord']]],
            ],
        ];

        $this->postJson('/api/posts/valid', $payload, $owner)
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.id', $telegram->id)
            ->assertJsonPath('0.valid', true)
            ->assertJsonPath('1.id', $discord->id)
            ->assertJsonPath('1.valid', true);

        // Duplicate channel in one submission is rejected.
        $this->postJson('/api/posts', [
            'type' => 'draft',
            'posts' => [
                ['integration' => ['id' => $telegram->id], 'value' => [['content' => 'One']]],
                ['integration' => ['id' => $telegram->id], 'value' => [['content' => 'Two']]],
            ],
        ], $owner)->assertUnprocessable();

        $draft = $this->postJson('/api/posts', $payload, $owner)
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.state', 'DRAFT')
            ->assertJsonPath('1.state', 'DRAFT')
            ->json();

        $firstPost = Post::query()->findOrFail($draft[0]['id']);
        $secondPost = Post::query()->findOrFail($draft[1]['id']);
        $this->assertNotNull($firstPost->batch_id);
        $this->assertSame($firstPost->batch_id, $secondPost->batch_id);

        $conflictingPayload = $payload;
        $conflictingPayload['posts'][1]['group'] = 'TelegramDraft';
        $this->postJson('/api/posts', $conflictingPayload, $owner)->assertConflict();

        $this->getJson('/api/posts/group/'.$draft[0]['group'], $owner)
            ->assertOk()
            ->assertJsonPath('group', $draft[0]['group'])
            ->assertJsonCount(1, 'siblings')
            ->assertJsonPath('siblings.0.group', $draft[1]['group'])
            ->assertJsonPath('siblings.0.posts.0.content', 'Hello Discord');

        $payload['type'] = 'now';
        $payload['posts'][0]['group'] = $draft[0]['group'];
        $payload['posts'][1]['group'] = $draft[1]['group'];

        $this->postJson('/api/posts', $payload, $owner)
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.state', 'PUBLISHED')
            ->assertJsonPath('0.releaseId', '77')
            ->assertJsonPath('1.state', 'PUBLISHED')
            ->assertJsonPath('1.releaseId', '999000111222333444');

        $this->postJson('/api/posts', $payload, $owner)
            ->assertOk()
            ->assertJsonPath('0.id', $draft[0]['id'])
            ->assertJsonPath('1.id', $draft[1]['id']);
        Http::assertSentCount(2);

        // Public API idempotency across multiple channels.
        $key = $this->getJson('/api/user/self', $owner)->assertOk()->json('publicApi');
        $publicPayload = [
            'type' => 'schedule',
            'date' => now()->addHour()->toISOString(),
            'posts' => [
                ['integration' => ['id' => $telegram->id], 'value' => [['content' => 'API Telegram']]],
                ['integration' => ['id' => $discord->id], 'value' => [['content' => 'API Discord']]],
            ],
        ];
        $headers = ['Authorization' => $key, 'Idempotency-Key' => 'multi-batch-1'];
        $created = $this->postJson('/api/public/v1/posts', $publicPayload, $headers)
            ->assertOk()
            ->assertJsonCount(2)
            ->json();
        $this->postJson('/api/public/v1/posts', $publicPayload, $headers)
            ->assertOk()
            ->assertJsonPath('0.id', $created[0]['id'])
            ->assertJsonPath('1.id', $created[1]['id']);
    }

    public function test_webhooks_crud_ssrf_isolation_and_send(): void
    {
        Http::fake(['https://hooks.example.test/*' => Http::response(['ok' => true], 200)]);

        [$owner, $org] = $this->account('webhook-owner@example.test');
        [$member] = $this->account('webhook-member@example.test', $org, 'USER');
        [$outsider, $otherOrg] = $this->account('webhook-other@example.test');

        $channel = $this->channel($org, 'bluesky', 'bsky-hook');
        $otherChannel = $this->channel($otherOrg, 'bluesky', 'bsky-other');

        $this->postJson('/api/webhooks', [
            'name' => 'Blocked', 'url' => 'https://private.example.test/hook', 'integrations' => [],
        ], $owner)->assertUnprocessable();

        $this->postJson('/api/webhooks', [
            'name' => 'HTTP blocked', 'url' => 'http://hooks.example.test/hook', 'integrations' => [],
        ], $owner)->assertUnprocessable();

        $this->postJson('/api/webhooks', [
            'name' => 'Foreign channel', 'url' => 'https://hooks.example.test/hook',
            'integrations' => [['id' => $otherChannel->id]],
        ], $owner)->assertUnprocessable();

        $this->postJson('/api/webhooks', [
            'name' => 'Member denied', 'url' => 'https://hooks.example.test/hook', 'integrations' => [],
        ], $member)->assertForbidden();

        $id = $this->postJson('/api/webhooks', [
            'name' => 'Launch hook',
            'url' => 'https://hooks.example.test/events',
            'integrations' => [['id' => $channel->id]],
        ], $owner)->assertCreated()->json('id');

        $this->getJson('/api/webhooks', $owner)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $id)
            ->assertJsonPath('0.name', 'Launch hook')
            ->assertJsonPath('0.integrations.0.integration.id', $channel->id);

        $this->putJson('/api/webhooks', [
            'id' => $id,
            'name' => 'All channels hook',
            'url' => 'https://hooks.example.test/v2',
            'integrations' => [],
        ], $owner)->assertOk()->assertJsonPath('id', $id);

        $this->getJson('/api/webhooks', $owner)
            ->assertOk()
            ->assertJsonPath('0.name', 'All channels hook')
            ->assertJsonCount(0, '0.integrations');

        $this->postJson('/api/webhooks/send?url='.urlencode('https://hooks.example.test/test'), ['event' => 'ping'], $owner)
            ->assertOk()
            ->assertExactJson(['send' => true]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://hooks.example.test/test' && $request['event'] === 'ping');

        $this->postJson('/api/webhooks/send?url='.urlencode('https://private.example.test/test'), [], $owner)
            ->assertUnprocessable();

        $this->deleteJson('/api/webhooks/'.$id, [], $outsider)->assertNotFound();
        $this->deleteJson('/api/webhooks/'.$id, [], $owner)->assertOk()->assertJsonPath('id', $id);
        $this->assertSoftDeleted('webhooks', ['id' => $id]);
        $this->getJson('/api/webhooks', $owner)->assertOk()->assertExactJson([]);
    }

    public function test_autopost_crud_ssrf_workflow_wiring_and_feed_preview(): void
    {
        $rss = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Feed</title>'
            .'<item><title>First</title><link>https://feeds.example.test/first</link><pubDate>Mon, 01 Dec 2026 00:00:00 +0000</pubDate><description>Hello RSS</description></item>'
            .'</channel></rss>';
        Http::fake(['https://feeds.example.test/rss.xml' => Http::response($rss, 200, ['Content-Type' => 'application/rss+xml'])]);

        [$owner, $org] = $this->account('autopost-owner@example.test');
        [$member] = $this->account('autopost-member@example.test', $org, 'USER');
        [$outsider] = $this->account('autopost-outsider@example.test');
        $channel = $this->channel($org, 'bluesky', 'bsky-auto');

        $this->postJson('/api/autopost/send?url='.urlencode('https://feeds.example.test/rss.xml'), [], $owner)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('url', 'https://feeds.example.test/first')
            ->assertJsonPath('description', 'Hello RSS');

        $this->postJson('/api/autopost/send?url='.urlencode('https://private.example.test/rss.xml'), [], $owner)
            ->assertUnprocessable();

        $payload = [
            'title' => 'Product blog',
            'content' => 'Check out our post',
            'lastUrl' => '',
            'onSlot' => false,
            'syncLast' => true,
            'url' => 'https://feeds.example.test/rss.xml',
            'active' => true,
            'addPicture' => false,
            'generateContent' => false,
            'integrations' => [['id' => $channel->id]],
        ];

        $this->postJson('/api/autopost', $payload, $member)->assertForbidden();

        $id = $this->postJson('/api/autopost', $payload, $owner)
            ->assertCreated()
            ->assertJsonPath('active', true)
            ->json('id');

        $this->assertDatabaseHas('orchestrator_jobs', [
            'unique_key' => 'plugs.autopost:'.$id,
            'status' => OrchestratorJob::QUEUED,
        ]);

        $listed = $this->getJson('/api/autopost', $owner)->assertOk()->assertJsonCount(1)->json('0');
        $this->assertSame($id, $listed['id']);
        $this->assertIsString($listed['integrations']);
        $this->assertSame([['id' => $channel->id]], json_decode($listed['integrations'], true, 512, JSON_THROW_ON_ERROR));

        $this->postJson('/api/autopost/'.$id.'/active', ['active' => false], $owner)
            ->assertOk()
            ->assertJsonPath('active', false);
        $this->assertDatabaseHas('orchestrator_jobs', [
            'unique_key' => 'plugs.autopost:'.$id,
            'status' => OrchestratorJob::CANCELLED,
        ]);

        $payload['title'] = 'Updated blog';
        $payload['active'] = true;
        $this->putJson('/api/autopost/'.$id, $payload, $owner)
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('active', true);
        $this->assertDatabaseHas('autoposts', ['id' => $id, 'title' => 'Updated blog', 'active' => 1]);

        $this->deleteJson('/api/autopost/'.$id, [], $outsider)->assertNotFound();
        $this->deleteJson('/api/autopost/'.$id, [], $owner)->assertOk()->assertJsonPath('id', $id);
        $this->assertSoftDeleted('autoposts', ['id' => $id]);
        $this->getJson('/api/autopost', $owner)->assertOk()->assertExactJson([]);
    }

    public function test_plugs_catalog_internal_plugs_and_channel_plug_crud(): void
    {
        [$owner, $org] = $this->account('plug-owner@example.test');
        [$member] = $this->account('plug-member@example.test', $org, 'USER');
        [$outsider] = $this->account('plug-outsider@example.test');

        $bluesky = $this->channel($org, 'bluesky', 'bsky-plug');
        $linkedin = $this->channel($org, 'linkedin', 'li-plug');

        config(['plugs.disable_x_analytics' => false]);
        $catalog = $this->getJson('/api/integrations/plug/list', $owner)->assertOk()->json('plugs');
        $this->assertSame(['x', 'bluesky', 'threads', 'linkedin-page'], array_column($catalog, 'identifier'));

        config(['plugs.disable_x_analytics' => true]);
        $filtered = $this->getJson('/api/integrations/plug/list', $owner)->assertOk()->json('plugs');
        $this->assertSame(['bluesky', 'threads', 'linkedin-page'], array_column($filtered, 'identifier'));

        $this->getJson('/api/integrations/x/internal-plugs', $owner)
            ->assertOk()
            ->assertJsonPath('internalPlugs.0.identifier', 'x-repost-post-users');
        $this->getJson('/api/integrations/linkedin/internal-plugs', $owner)
            ->assertOk()
            ->assertJsonCount(2, 'internalPlugs');
        $this->getJson('/api/integrations/bluesky/internal-plugs', $owner)
            ->assertOk()
            ->assertExactJson(['internalPlugs' => []]);

        // LinkedIn personal profile has no global plugs.
        $this->postJson('/api/integrations/'.$linkedin->id.'/plugs', [
            'func' => 'autoRepostPost', 'fields' => [['name' => 'likesAmount', 'value' => '5']],
        ], $owner)->assertUnprocessable();

        $this->postJson('/api/integrations/'.$bluesky->id.'/plugs', [
            'func' => 'autoPlugPost',
            'fields' => [['name' => 'likesAmount', 'value' => 'abc'], ['name' => 'post', 'value' => 'Hello']],
        ], $owner)->assertUnprocessable();

        $this->postJson('/api/integrations/'.$bluesky->id.'/plugs', [
            'func' => 'autoPlugPost',
            'fields' => [['name' => 'likesAmount', 'value' => 10], ['name' => 'post', 'value' => 'Follow up link']],
        ], $member)->assertForbidden();

        $saved = $this->postJson('/api/integrations/'.$bluesky->id.'/plugs', [
            'func' => 'autoPlugPost',
            'fields' => [['name' => 'likesAmount', 'value' => 10], ['name' => 'post', 'value' => 'Follow up link']],
        ], $owner)->assertOk()->json();

        $this->assertSame('autoPlugPost', $saved['plugFunction']);
        $this->assertTrue($saved['activated']);
        $this->assertIsString($saved['data']);
        $this->assertSame([
            ['name' => 'likesAmount', 'value' => '10'],
            ['name' => 'post', 'value' => 'Follow up link'],
        ], json_decode($saved['data'], true, 512, JSON_THROW_ON_ERROR));

        $this->getJson('/api/integrations/'.$bluesky->id.'/plugs', $outsider)->assertNotFound();
        $this->getJson('/api/integrations/'.$bluesky->id.'/plugs', $owner)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $saved['id']);

        $this->putJson('/api/integrations/plugs/'.$saved['id'].'/activate', ['status' => false], $outsider)->assertNotFound();
        $this->putJson('/api/integrations/plugs/'.$saved['id'].'/activate', ['status' => false], $owner)
            ->assertOk()
            ->assertJsonPath('activated', false);
        $this->assertDatabaseHas('plugs', ['id' => $saved['id'], 'activated' => 0]);
    }

    /** @return array{0: array<string, string>, 1: string} */
    private function account(string $email, ?string $organizationId = null, string $role = 'SUPERADMIN'): array
    {
        if ($organizationId === null) {
            $response = $this->postJson('/api/auth/register', [
                'email' => $email, 'company' => 'API parity workspace', 'provider' => 'LOCAL', 'password' => 'Local sample password',
            ])->assertOk();
            $org = User::query()->where('email', $email)->firstOrFail()->activeMemberships()->firstOrFail()->organization_id;

            return [['auth' => $response->getCookie('auth', false)->getValue()], $org];
        }

        $user = new User(['email' => $email, 'provider_name' => 'LOCAL', 'timezone' => 0]);
        $user->forceFill(['password' => bcrypt('Local sample password'), 'activated' => true])->save();
        $membership = Organization::query()->findOrFail($organizationId)->memberships()->make(['user_id' => $user->id]);
        $membership->forceFill(['role' => $role])->save();

        $login = $this->postJson('/api/auth/login', [
            'email' => $email, 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return [['auth' => $login->getCookie('auth', false)->getValue()], $organizationId];
    }

    private function channel(string $organizationId, string $provider, string $accountId, array $attributes = []): SocialConnection
    {
        return SocialConnection::query()->create($attributes + [
            'organization_id' => $organizationId,
            'provider' => $provider,
            'account_id' => $accountId,
            'handle' => $accountId,
            'access_token' => $attributes['access_token'] ?? 'token-'.$accountId,
            'app_password' => $provider === 'bluesky' ? 'test-abcd-efgh-ijkl' : null,
            'disabled' => false,
            'refresh_needed' => false,
            'credential_version' => (string) Str::uuid(),
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\SocialConnection;
use App\Models\User;
use App\Social\TikTokBusiness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ProviderAndParityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
    }

    public function test_tiktok_business_catalog_functions_and_analytics_across_providers(): void
    {
        config()->set('postiz.tiktok_business_client_id', 'ttb-client');
        config()->set('postiz.tiktok_business_client_secret', 'ttb-secret');
        config()->set('postiz.facebook_disable_insights', false);
        config()->set('postiz.frontend_url', 'https://app.postiz.example');

        Http::fake([
            'https://business-api.tiktok.com/open_api/v1.3/discovery/cml/trending_list/*' => Http::response([
                'code' => 0,
                'data' => [
                    'list' => [[
                        'commercial_music_name' => 'Sunny Upbeat',
                        'artist' => 'Postiz Studio',
                        'duration' => 15,
                        'full_duration_song_clip' => ['song_clip_id' => 'clip-123'],
                    ]],
                ],
            ], 200),
            'https://business-api.tiktok.com/open_api/v1.3/business/publish/location/*' => Http::response([
                'code' => 0,
                'data' => ['locations' => [['location_id' => 'loc-1', 'location_name' => 'San Francisco', 'location_address' => 'CA']]],
            ], 200),
            'https://business-api.tiktok.com/open_api/v1.3/business/get/*' => Http::response([
                'code' => 0,
                'data' => ['followers_count' => 1200, 'following_count' => 55, 'total_likes' => 9800, 'videos_count' => 14],
            ], 200),
            'https://business-api.tiktok.com/open_api/v1.3/business/video/list/*' => Http::response([
                'code' => 0,
                'data' => ['videos' => [['item_id' => 'vid-1', 'video_views' => 4500, 'likes' => 300, 'comments' => 12, 'shares' => 8]]],
            ], 200),
            'https://graph.facebook.com/v23.0/fb-page-1/insights*' => Http::response([
                'data' => [
                    ['name' => 'page_total_media_view_unique', 'values' => [['value' => 880, 'end_time' => now()->toIso8601String()]]],
                ],
            ], 200),
            'https://api.x.com/2/users/x-user-1/tweets*' => Http::response([
                'data' => [[
                    'id' => 'tweet-1',
                    'public_metrics' => ['impression_count' => 500, 'bookmark_count' => 3, 'like_count' => 42, 'quote_count' => 2, 'reply_count' => 5, 'retweet_count' => 9],
                ]],
            ], 200),
        ]);

        [$auth, $org] = $this->account('analytics-owner@example.test');

        $this->getJson('/api/integrations', $auth)
            ->assertOk()
            ->assertJsonFragment(['identifier' => 'tiktok-business']);

        $ttb = $this->channel($org, 'tiktok-business', 'ttb-acct-1');
        $fb = $this->channel($org, 'facebook', 'fb-page-1');
        $x = $this->channel($org, 'x', 'x-user-1');

        $this->postJson('/api/integrations/function', [
            'id' => $ttb->id,
            'name' => 'musicSearch',
            'data' => ['genre' => 'POP'],
        ], $auth)->assertOk()->assertJsonPath('0.id', 'clip-123');

        $this->postJson('/api/integrations/function', [
            'id' => $ttb->id,
            'name' => 'locationSearch',
            'data' => ['q' => 'San'],
        ], $auth)->assertOk()->assertJsonPath('0.id', 'loc-1');

        $this->getJson('/api/analytics/'.$ttb->id, $auth)
            ->assertOk()
            ->assertJsonFragment(['label' => 'Followers']);

        $this->getJson('/api/analytics/'.$fb->id.'?date=7', $auth)
            ->assertOk()
            ->assertJsonFragment(['label' => 'Page Impressions']);

        $this->getJson('/api/analytics/'.$x->id.'?date=7', $auth)
            ->assertOk()
            ->assertJsonFragment(['label' => 'IMPRESSION']);

        $ttbPost = Post::query()->create([
            'organization_id' => $org,
            'social_connection_id' => $ttb->id,
            'group_key' => (string) Str::uuid(),
            'content' => 'TTB video launch',
            'publish_date' => now()->subDay(),
            'published_at' => now()->subDay(),
            'state' => 'PUBLISHED',
            'release_id' => 'vid-1',
        ]);

        $this->getJson('/api/analytics/post/'.$ttbPost->id, $auth)
            ->assertOk()
            ->assertJsonFragment(['label' => 'Views']);
    }

    public function test_integration_and_post_parity_endpoints(): void
    {
        config()->set('postiz.jwt_secret', 'parity-jwt-secret-key-for-testing');
        Http::fake([
            'https://api.telegram.org/bot123456:tg-test/getUpdates' => Http::response([
                'ok' => true,
                'result' => [[
                    'message' => ['chat' => ['id' => -100777888, 'title' => 'Postiz Launch Group', 'type' => 'supergroup']],
                ]],
            ], 200),
            'https://www.moltbook.com/api/v1/agents/register' => Http::response([
                'agent' => ['api_key' => 'mb-key-1', 'claim_url' => 'https://moltbook.test/claim', 'verification_code' => 'ABC123'],
            ], 200),
            'https://www.moltbook.com/api/v1/agents/status' => Http::response(['status' => 'claimed'], 200),
        ]);

        [$auth, $org] = $this->account('parity-owner@example.test');
        $user = User::query()->where('email', 'parity-owner@example.test')->firstOrFail();

        $channel = $this->channel($org, 'telegram', '-100777888', ['access_token' => '123456:tg-test']);

        // Customers, group, custom-name, settings, time, disable/enable
        $this->putJson('/api/integrations/'.$channel->id.'/customer-name', ['name' => 'Acme Corp'], $auth)
            ->assertOk()->assertJsonPath('customer.name', 'Acme Corp');

        $customers = $this->getJson('/api/integrations/customers', $auth)->assertOk()->json();
        $this->assertCount(1, $customers);
        $this->putJson('/api/integrations/customers/'.$customers[0]['id'], ['name' => 'Acme Global'], $auth)
            ->assertOk()->assertJsonPath('name', 'Acme Global');

        $this->putJson('/api/integrations/'.$channel->id.'/group', ['group' => 'VIP'], $auth)
            ->assertOk()->assertJsonPath('group', 'VIP');
        $this->putJson('/api/integrations/'.$channel->id.'/custom-name', ['name' => 'Telegram Announcements'], $auth)
            ->assertOk()->assertJsonPath('customName', 'Telegram Announcements');
        $this->postJson('/api/integrations/'.$channel->id.'/nickname', ['name' => 'TG Alerts'], $auth)
            ->assertOk()->assertJsonPath('name', 'TG Alerts');
        $this->postJson('/api/integrations/'.$channel->id.'/settings', ['additionalSettings' => '{"parseMode":"HTML"}'], $auth)
            ->assertOk();
        $this->postJson('/api/integrations/'.$channel->id.'/time', ['time' => [['time' => 600], ['time' => 960]]], $auth)
            ->assertOk()->assertJsonCount(2, 'time');

        $this->postJson('/api/integrations/disable', ['id' => $channel->id], $auth)
            ->assertOk()->assertJsonPath('disabled', true);
        $this->postJson('/api/integrations/enable', ['id' => $channel->id], $auth)
            ->assertOk()->assertJsonPath('disabled', false);

        // Telegram updates + Moltbook + Extension refresh
        $this->getJson('/api/integrations/telegram/updates?word=Launch&id='.$channel->id, $auth)
            ->assertOk()->assertJsonPath('chats.0.id', '-100777888');
        $this->postJson('/api/integrations/moltbook/register', ['name' => 'PostizBot', 'description' => 'Helper'], $auth)
            ->assertOk()->assertJsonPath('apiKey', 'mb-key-1');
        $this->getJson('/api/integrations/moltbook/status?apiKey=mb-key-1', $auth)
            ->assertOk()->assertJsonPath('claimed', true);

        // Post parity: find-slot, separate-posts, comments + resolve, missing, release-id, old, debug-export
        $slot = $this->getJson('/api/posts/find-slot/'.$channel->id, $auth)->assertOk()->json('date');
        $this->assertNotEmpty($slot);

        $this->postJson('/api/posts/separate-posts', [
            'content' => 'First sentence with enough words to split cleanly across multiple thread posts for verification.',
            'len' => 45,
        ], $auth)->assertOk()->assertJsonCount(3);

        $groupKey = (string) Str::uuid();
        $post = Post::query()->create([
            'organization_id' => $org,
            'social_connection_id' => $channel->id,
            'group_key' => $groupKey,
            'content' => 'Published launch update',
            'publish_date' => now()->subDay(),
            'published_at' => now()->subDay(),
            'state' => 'PUBLISHED',
        ]);

        $comment = $this->postJson('/api/posts/'.$post->id.'/comments', ['content' => 'Please double check hashtag'], $auth)
            ->assertCreated();
        $this->putJson('/api/posts/comments/'.$comment->json('id').'/resolve', ['resolved' => true], $auth)
            ->assertOk()->assertJsonPath('resolved', true);

        $this->getJson('/api/posts/'.$post->id.'/missing', $auth)
            ->assertOk()->assertJsonPath('missing', []);
        $this->putJson('/api/posts/'.$post->id.'/release-id', ['releaseId' => 'tg-msg-999'], $auth)
            ->assertOk()->assertJsonPath('releaseId', 'tg-msg-999');
        $this->getJson('/api/posts/old', $auth)
            ->assertOk()->assertJsonPath('posts.0.id', $post->id);

        $this->getJson('/api/posts/group/'.$groupKey.'/debug-export', $auth)->assertForbidden();
        $user->forceFill(['is_super_admin' => true])->save();
        $this->getJson('/api/posts/group/'.$groupKey.'/debug-export', $auth)
            ->assertOk()->assertJsonPath('posts.0.commentsCount', 1);
    }

    public function test_facebook_business_pages_and_multi_page_selection(): void
    {
        config([
            'postiz.facebook_app_id' => 'fb-app',
            'postiz.facebook_app_secret' => 'fb-secret',
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.facebook_graph_version' => 'v26.0',
            'postiz.facebook_scopes' => 'pages_show_list,pages_read_engagement,pages_manage_posts',
        ]);
        $base = 'https://graph.facebook.com/v26.0/';
        Http::fake([
            $base.'oauth/access_token?*' => Http::sequence()
                ->push(['access_token' => 'short-token'])
                ->push(['access_token' => 'long-token']),
            $base.'me/accounts?*' => Http::response([
                'data' => [[
                    'id' => '101',
                    'name' => 'Shubh Moment',
                    'username' => 'shubhmoment',
                    'access_token' => 'page-token-101',
                    'tasks' => ['MANAGE', 'CREATE_CONTENT'],
                    'picture' => ['data' => ['url' => 'https://cdn.example.test/101.jpg']],
                ]],
            ]),
            $base.'me/businesses?*' => Http::response(['data' => [['id' => '9001']]]),
            $base.'9001/owned_pages?*' => Http::response([
                'data' => [[
                    'id' => '102',
                    'name' => 'NEXT EVENT',
                    'access_token' => 'page-token-102',
                    'picture' => ['data' => ['url' => 'https://cdn.example.test/102.jpg']],
                ]],
            ]),
            $base.'9001/client_pages?*' => Http::response([
                'data' => [[
                    'id' => '103',
                    'name' => 'Nuovella.in',
                    'access_token' => 'page-token-103',
                    'picture' => ['data' => ['url' => 'https://cdn.example.test/103.jpg']],
                ]],
            ]),
        ]);

        [$auth, $org] = $this->account('fb-multi@example.test');
        $authUrl = $this->getJson('/api/integrations/social/facebook', $auth)
            ->assertOk()
            ->json('url');
        $this->assertStringContainsString('pages_manage_posts', urldecode($authUrl));
        $this->assertStringNotContainsString('pages_manage_engagement', urldecode($authUrl));
        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $query);

        $connect = $this->postJson('/api/integrations/social-connect/facebook', [
            'state' => $query['state'],
            'code' => 'fb-oauth-code',
        ], $auth)->assertOk()
            ->assertJsonPath('inBetweenSteps', true)
            ->assertJsonCount(3, 'pages');

        $selection = $connect->json('id');
        $this->postJson('/api/integrations/provider/'.$selection.'/connect', [
            'pages' => ['101', '102', '103'],
        ], $auth)
            ->assertOk()
            ->assertJsonCount(3, 'connectedIds');

        $this->assertDatabaseHas('social_connections', [
            'organization_id' => $org,
            'provider' => 'facebook',
            'account_id' => '102',
            'handle' => 'NEXT EVENT',
        ]);

        $this->getJson('/api/integrations/list', $auth)
            ->assertOk()
            ->assertJsonCount(3, 'integrations')
            ->assertJsonFragment(['picture' => 'https://cdn.example.test/102.jpg']);
    }

    /** @return array{0: array<string, string>, 1: string} */
    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Parity Workspace', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();
        $org = User::query()->where('email', $email)->firstOrFail()->activeMemberships()->firstOrFail()->organization_id;

        return [['auth' => $response->getCookie('auth', false)->getValue()], $org];
    }

    private function channel(string $organizationId, string $provider, string $accountId, array $attributes = []): SocialConnection
    {
        return SocialConnection::query()->create($attributes + [
            'organization_id' => $organizationId,
            'provider' => $provider,
            'account_id' => $accountId,
            'handle' => $accountId,
            'access_token' => $attributes['access_token'] ?? 'token-'.$accountId,
            'disabled' => false,
            'refresh_needed' => false,
            'credential_version' => (string) Str::uuid(),
        ]);
    }
}

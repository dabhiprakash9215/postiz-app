<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class LaunchFeaturesTest extends TestCase
{
    use DatabaseTransactions;

    public function test_public_key_rotation_is_scoped_and_supports_sdk_actions(): void
    {
        Storage::fake('local');
        [$owner, $org] = $this->account('sdk-owner@example.test');
        [$other, $otherOrg] = $this->account('sdk-other@example.test');
        $channel = $this->bluesky($org);
        $otherChannel = $this->bluesky($otherOrg);
        $key = $this->getJson('/api/user/self', $owner)->assertOk()->json('publicApi');
        $otherKey = $this->getJson('/api/user/self', $other)->assertOk()->json('publicApi');
        $this->assertDatabaseHas('organizations', ['id' => $org, 'api_key_hash' => hash('sha256', $key)]);
        $this->assertNotSame($key, DB::table('organizations')->where('id', $org)->value('api_key_ciphertext'));

        $api = ['Authorization' => $key];
        $outsider = ['Authorization' => 'Bearer '.$otherKey];
        $this->getJson('/api/public/v1/me')->assertUnauthorized();
        $this->getJson('/api/public/v1/me', $api)->assertJsonPath('organization.id', $org)->assertJsonPath('user', null);
        $this->getJson('/api/public/v1/me', $api + ['x-postiz-org' => $otherOrg])->assertForbidden();
        $this->getJson('/api/public/v1/integrations', $api)->assertJsonCount(1)->assertJsonPath('0.id', $channel->id);
        $this->getJson('/api/public/v1/integrations', $outsider)->assertJsonPath('0.id', $otherChannel->id);

        $media = $this->withHeaders($api)->post('/api/public/v1/upload', ['file' => UploadedFile::fake()->image('sdk.png')])->assertCreated()->json();
        $this->assertStringContainsString('/api/public/v1/media/', $media['path']);
        $this->getJson('/api/public/v1/media/'.$media['id'].'/file', $outsider)->assertNotFound();
        $this->getJson('/api/public/v1/media/'.$media['id'].'/status', $api)->assertJsonPath('status', 'ready');

        $payload = ['type' => 'schedule', 'date' => now()->addHour()->toISOString(), 'posts' => [[
            'integration' => ['id' => $channel->id], 'value' => [['content' => 'SDK scheduled post', 'image' => [['id' => $media['id']]]]],
        ]]];
        $requestHeaders = $api + ['Idempotency-Key' => 'sdk-example'];
        $id = $this->postJson('/api/public/v1/posts', $payload, $requestHeaders)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->postJson('/api/public/v1/posts', $payload, $requestHeaders)->assertOk()->assertJsonPath('0.id', $id);
        $this->deleteJson('/api/public/v1/posts/'.$id, [], $outsider)->assertNotFound();
        $this->deleteJson('/api/public/v1/posts/'.$id, [], $api)->assertOk();

        $this->postJson('/api/user/api-key/rotate', [], $owner)->assertOk();
        $this->getJson('/api/public/v1/me', $api)->assertUnauthorized();
        $rotated = $this->getJson('/api/user/self', $owner)->assertOk()->json('publicApi');
        $this->assertNotSame($key, $rotated);
        $this->getJson('/api/public/v1/me', ['Authorization' => $rotated])->assertOk();
        DB::table('organization_user')->where('organization_id', $org)->update(['role' => 'USER']);
        $this->getJson('/api/user/self', $owner)->assertJsonPath('publicApi', '');
        $this->postJson('/api/user/api-key/rotate', [], $owner)->assertForbidden();
    }

    public function test_analytics_groups_current_bluesky_counts_by_publication_date(): void
    {
        [$owner, $org] = $this->account('analytics-owner@example.test');
        [$other] = $this->account('analytics-other@example.test');
        $channel = $this->bluesky($org);
        $date = now()->subDay()->startOfDay();
        $firstUri = 'at://did:plc:launchfixture/app.bsky.feed.post/3aaaaaaaaaaaa';
        $secondUri = 'at://did:plc:launchfixture/app.bsky.feed.post/3bbbbbbbbbbbb';
        foreach ([$firstUri, $secondUri] as $index => $uri) {
            Post::create([
                'organization_id' => $org, 'social_connection_id' => $channel->id, 'group_key' => 'analytics-'.$index,
                'content' => 'Sample post', 'state' => 'PUBLISHED', 'publish_date' => $date, 'published_at' => $date, 'release_id' => $uri,
            ]);
        }
        Http::preventStrayRequests();
        Http::fake(['https://public.api.bsky.app/xrpc/app.bsky.feed.getPosts?*' => Http::response(['posts' => [
            ['uri' => $firstUri, 'likeCount' => 3, 'replyCount' => 1],
            ['uri' => $secondUri, 'likeCount' => 4, 'replyCount' => 2],
            ['uri' => 'at://different/app.bsky.feed.post/unrequested', 'likeCount' => 99],
        ]])]);

        $url = '/api/analytics/'.$channel->id.'?date=7';
        $this->getJson($url, $other)->assertNotFound();
        Http::assertNothingSent();
        $this->getJson($url, $owner)->assertOk()->assertJsonPath('0.label', 'Likes')
            ->assertJsonPath('0.data.0.date', $date->toDateString())->assertJsonPath('0.data.0.total', 7)
            ->assertJsonPath('1.data.0.total', 3)->assertJsonMissingPath('0.percentageChange');
        $this->getJson($url, $owner)->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => substr_count($request->url(), 'uris=') === 2 && ! $request->hasHeader('Authorization'));
    }

    public function test_mastodon_oauth_reuses_scheduler_and_idempotency_key_for_retries(): void
    {
        $this->freezeSecond();
        config([
            'postiz.mastodon_origin' => 'https://mastodon.example', 'postiz.frontend_url' => 'https://postiz.example',
            'postiz.mastodon_client_id' => 'fixture-client', 'postiz.mastodon_client_secret' => 'fixture-secret',
        ]);
        Storage::fake('local');
        [$owner] = $this->account('mastodon-owner@example.test');
        [$other] = $this->account('mastodon-other@example.test');
        $authorize = $this->getJson('/api/integrations/social/mastodon', $owner)->assertOk()->json('url');
        parse_str(parse_url($authorize, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('https://postiz.example/integrations/social/mastodon', $query['redirect_uri']);
        $calls = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://mastodon.example/oauth/token' => Http::response(['access_token' => 'test-token', 'scope' => $query['scope']]),
            'https://mastodon.example/api/v1/accounts/verify_credentials' => Http::response(['id' => '1234', 'acct' => 'pilot']),
            'https://mastodon.example/api/v2/media' => Http::response(['id' => '456']),
            'https://mastodon.example/api/v1/statuses' => function (Request $request) use (&$calls) {
                $calls[] = $request->header('Idempotency-Key')[0];

                return count($calls) === 1 ? Http::response([], 503) : Http::response(['id' => '987', 'url' => 'https://mastodon.example/@pilot/987']);
            },
        ]);
        $callback = ['state' => $query['state'], 'code' => 'authorized-code'];
        $route = '/api/integrations/social-connect/mastodon';
        $this->postJson($route, $callback, $other)->assertBadRequest();
        Http::assertNothingSent();
        $id = $this->postJson($route, $callback, $owner)->assertOk()->json('id');
        $this->postJson($route, $callback, $owner)->assertBadRequest();
        Http::assertSent(function (Request $request) use ($query): bool {
            return str_ends_with($request->url(), '/oauth/token')
                && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge'];
        });
        $this->assertNotSame('test-token', DB::table('social_connections')->where('id', $id)->value('access_token'));
        $this->getJson('/api/integrations/list', $owner)->assertJsonPath('integrations.0.identifier', 'mastodon');
        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('mastodon.jpg')])->assertCreated()->json('id');
        $post = $this->postJson('/api/posts', ['type' => 'schedule', 'date' => now()->addMinute()->toISOString(), 'posts' => [[
            'integration' => ['id' => $id], 'value' => [['content' => 'Mastodon scheduled text', 'image' => [['id' => $image, 'alt' => 'Release image']]]],
        ]]], $owner)->assertOk()->json('0.id');

        $this->travel(1)->minutes();
        $this->assertSame('retry', app(ScheduledPublishing::class)->run($post));
        $this->travel(1)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($post));
        $this->assertSame([$post, $post], $calls);
        $this->assertDatabaseHas('posts', ['id' => $post, 'release_id' => '987', 'state' => 'PUBLISHED']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/v1/statuses') && $request['media_ids'] === ['456']);

        $expired = Post::create([
            'organization_id' => SocialConnection::findOrFail($id)->organization_id, 'social_connection_id' => $id,
            'group_key' => 'MastodonExpired', 'state' => 'ERROR', 'content' => 'Uncertain earlier post',
            'record_key' => '3jzfcijpj2z2a', 'publish_date' => now()->subHour(), 'provider_write_started_at' => now()->subHour(),
        ]);
        $this->postJson('/api/posts', ['type' => 'now', 'posts' => [[
            'group' => $expired->group_key, 'integration' => ['id' => $id],
            'value' => [['content' => 'Uncertain earlier post', 'image' => []]],
        ]]], $owner)->assertStatus(502);
        $this->assertSame([$post, $post], $calls);
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Release test workspace', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return [['auth' => $response->getCookie('auth', false)->getValue()], $response->getCookie('showorg', false)->getValue()];
    }

    private function bluesky(string $org): SocialConnection
    {
        return SocialConnection::create([
            'organization_id' => $org, 'provider' => 'bluesky', 'account_id' => 'did:plc:launchfixture',
            'handle' => 'release.bsky.social', 'app_password' => 'test-abcd-efgh-ijkl',
        ]);
    }
}

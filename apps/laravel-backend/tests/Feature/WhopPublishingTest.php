<?php

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class WhopPublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const API = 'https://api.whop.com/api/v1/';
    private const TOKEN = 'https://api.whop.com/oauth/token';

    public function test_whop_paginates_scoped_choices_and_refreshes_pkce_authorization_for_a_scheduled_forum_post(): void
    {
        $this->freezeSecond();
        $this->configure();
        Http::fake([
            self::TOKEN => Http::sequence()
                ->push(['access_token' => 'original', 'refresh_token' => 'refresh', 'expires_in' => 3600])
                ->push(['access_token' => 'renewed', 'refresh_token' => 'rotated', 'expires_in' => 3600]),
            'https://api.whop.com/oauth/userinfo' => Http::response(['sub' => 'user_fixture', 'name' => 'Whop owner']),
            self::API.'accounts?first=50&after=cursor' => Http::response(['data' => [['id' => 'biz_two', 'title' => 'Second company']]]),
            self::API.'accounts?first=50' => Http::response([
                'data' => [['id' => 'biz_one', 'title' => 'First company']],
                'page_info' => ['has_next_page' => true, 'end_cursor' => 'cursor'],
            ]),
            self::API.'forums?account_id=biz_one&first=50' => Http::response(['data' => [
                ['id' => 'forum_one', 'experience' => ['id' => 'exp_one', 'name' => 'Main forum']],
            ]]),
            self::API.'forum_posts' => Http::response(['id' => 'post_fixture'], 201),
        ]);
        $owner = $this->account('whop-owner@example.test');
        $other = $this->account('whop-other@example.test');
        $channel = $this->connect($owner);
        $companies = ['id' => $channel, 'name' => 'companies'];
        $this->postJson('/api/integrations/function', $companies, $other)->assertNotFound();
        $this->postJson('/api/integrations/function', $companies, $owner)->assertOk()->assertExactJson([
            ['id' => 'biz_one', 'name' => 'First company'], ['id' => 'biz_two', 'name' => 'Second company'],
        ]);
        $this->postJson('/api/integrations/function', ['id' => $channel, 'name' => 'experiences', 'data' => ['id' => 'biz_one']], $owner)
            ->assertOk()->assertExactJson([['id' => 'exp_one', 'name' => 'Main forum']]);
        $this->getJson('/api/integrations/'.$channel, $owner)->assertOk()
            ->assertJsonPath('editor', 'markdown')->assertJsonPath('allowsAttachments', false);
        $payload = $this->payload($channel, ['company' => 'biz_one', 'experience' => 'exp_one', 'title' => 'Forum update']);
        $payload['type'] = 'schedule';
        $payload['date'] = now()->addHours(2)->toISOString();
        $post = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(3)->hours();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($post));
        $this->assertDatabaseHas('posts', ['id' => $post, 'release_id' => 'post_fixture', 'release_url' => 'https://whop.com/experiences/exp_one/post_fixture']);
        $this->assertSame('rotated', SocialConnection::findOrFail($channel)->refresh_token);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'forum_posts'
            && $request->hasHeader('Authorization', 'Bearer renewed') && $request['experience_id'] === 'exp_one'
            && $request['title'] === 'Forum update' && $request['content'] === '**A forum post**');
    }

    public function test_whop_rejects_a_mismatched_company_and_preserves_the_write_guard_when_a_receipt_is_missing(): void
    {
        $this->configure();
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'original', 'refresh_token' => 'refresh', 'expires_in' => 3600]),
            'https://api.whop.com/oauth/userinfo' => Http::response(['sub' => 'user_fixture']),
            self::API.'forums?account_id=biz_wrong&first=50' => Http::response(['data' => []]),
            self::API.'forums?account_id=biz_one&first=50' => Http::response(['data' => [['experience' => ['id' => 'exp_one', 'name' => 'Main forum']]]]),
            self::API.'forum_posts' => Http::response([], 201),
        ]);
        $owner = $this->account('whop@example.test');
        $channel = $this->connect($owner);
        $payload = $this->payload($channel, ['company' => 'biz_wrong', 'experience' => 'exp_one']);
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Whop did not list this forum under the selected company. Choose the forum again.');
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'forum_posts');
        $payload['posts'][0]['settings']['company'] = 'biz_one';
        $payload['posts'][0]['group'] = 'whop-missing-receipt';
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Whop did not return a usable forum post receipt.');
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Check Whop for this post before sending it again.');
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::API.'forum_posts'));
    }

    private function configure(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.whop_client_id' => 'app_id', 'postiz.whop_client_secret' => 'app_secret']);
        Http::preventStrayRequests();
    }

    private function connect(array $owner): string
    {
        $url = $this->getJson('/api/integrations/social/whop', $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/whop', $params['redirect_uri']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertNotEmpty($params['nonce']);
        $channel = $this->postJson('/api/integrations/social-connect/whop', ['state' => $params['state'], 'code' => 'oauth-code'], $owner)
            ->assertOk()->json('id');
        Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN && $request['client_secret'] === 'app_secret'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);

        return $channel;
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function payload(string $channel, array $settings): array
    {
        return ['type' => 'now', 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => $settings,
            'value' => [['content' => '<p><strong>A forum post</strong></p>']],
        ]]];
    }
}

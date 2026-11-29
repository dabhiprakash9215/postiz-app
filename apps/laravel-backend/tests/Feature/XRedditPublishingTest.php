<?php

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class XRedditPublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_x_pkce_and_image_publication_return_a_post_receipt(): void
    {
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.x_oauth_client_id' => 'x-id', 'postiz.x_oauth_client_secret' => 'x-secret',
        ]);
        Storage::fake('local');
        Http::preventStrayRequests();
        $base = 'https://api.x.com/2/';
        Http::fake([
            $base.'oauth2/token' => Http::response(['access_token' => 'x-access', 'refresh_token' => 'x-refresh', 'expires_in' => 7200]),
            $base.'users/me' => Http::response(['data' => ['id' => '123', 'username' => 'x_fixture']]),
            $base.'media/upload' => Http::response(['data' => ['id' => '456']]),
            $base.'tweets' => Http::sequence()->push(['data' => ['id' => '789']], 201)->push([], 201),
        ]);
        $owner = $this->account('x-owner@example.test');
        $other = $this->account('x-other@example.test');
        $params = $this->authorization($owner, 'x');
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertStringContainsString('media.write', $params['scope']);
        $callback = ['state' => $params['state'], 'code' => 'x-code'];
        $this->postJson('/api/integrations/social-connect/x', $callback, $other)->assertStatus(400);
        $channel = $this->postJson('/api/integrations/social-connect/x', $callback, $owner)->assertOk()->json('id');
        $this->postJson('/api/integrations/social-connect/x', $callback, $owner)->assertStatus(400);
        Http::assertSent(fn (Request $request) => $request->url() === $base.'oauth2/token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('x-id:x-secret'))
            && $request['grant_type'] === 'authorization_code'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);

        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('x.png')])
            ->assertCreated()->json('id');
        $payload = ['type' => 'now', 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => '<p>Example on X</p>', 'image' => [['id' => $image]]]],
        ]]];
        $this->postJson('/api/posts', $payload, $owner)->assertOk()
            ->assertJsonPath('0.releaseId', '789')->assertJsonPath('0.releaseURL', 'https://x.com/i/web/status/789');
        Http::assertSent(fn (Request $request) => $request->url() === $base.'media/upload'
            && $request['media_category'] === 'tweet_image' && str_starts_with(base64_decode($request['media']), "\x89PNG"));
        Http::assertSent(fn (Request $request) => $request->url() === $base.'tweets'
            && $request->hasHeader('Authorization', 'Bearer x-access')
            && $request['media'] === ['media_ids' => ['456']] && $request['text'] === 'Example on X');

        $payload['posts'][0]['group'] = 'x-missing-receipt';
        $payload['posts'][0]['value'] = [['content' => str_repeat('界', 141)]];
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable();
        $payload['posts'][0]['value'] = [['content' => str_repeat("\u{1F440}", 141)]];
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable();
        $payload['posts'][0]['value'] = [['content' => 'Post with missing receipt']];
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502);
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Check X (Twitter) for this post before sending it again.');
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->url() === $base.'tweets'));
    }

    public function test_reddit_schedules_markdown_and_refreshes_an_expired_access_token(): void
    {
        $this->freezeSecond();
        $config = [
            'postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.reddit_client_id' => 'reddit-id',
            'postiz.reddit_client_secret' => 'reddit-secret', 'postiz.reddit_user_agent' => 'web:postiz-test:1.0 (by /u/example)',
        ];
        config($config);
        Http::preventStrayRequests();
        $tokenUrl = 'https://www.reddit.com/api/v1/access_token';
        $submitUrl = 'https://oauth.reddit.com/api/submit';
        Http::fake([
            $tokenUrl => Http::sequence()
                ->push(['access_token' => 'original', 'refresh_token' => 'reddit-refresh', 'expires_in' => 3600])
                ->push(['access_token' => 'renewed', 'expires_in' => 3600]),
            'https://oauth.reddit.com/api/v1/me' => Http::response(['id' => 'abc123', 'name' => 'reddit_fixture']),
            $submitUrl => Http::response(['json' => ['errors' => [], 'data' => ['name' => 't3_def456']]]),
        ]);
        $owner = $this->account('reddit-owner@example.test');
        $params = $this->authorization($owner, 'reddit');
        $this->assertSame('permanent', $params['duration']);
        $channel = $this->postJson('/api/integrations/social-connect/reddit', ['state' => $params['state'], 'code' => 'reddit-code'], $owner)
            ->assertOk()->json('id');
        $this->getJson('/api/integrations/'.$channel, $owner)->assertOk()
            ->assertJsonPath('allowsAttachments', false)->assertJsonPath('editor', 'markdown');
        $flair = '56c398cf-4ad5-42f6-9f6a-4ea7e875631c';
        $payload = ['type' => 'schedule', 'date' => now()->addHours(2)->toISOString(), 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => '<p><strong>Markdown</strong> test</p>']],
        ]]];
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable();
        $payload['posts'][0]['settings'] = ['title' => 'Example title', 'subreddit' => '/r/postiz_test', 'flair_id' => $flair];
        $post = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(3)->hours();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($post));
        $this->assertDatabaseHas('posts', ['id' => $post, 'release_id' => 'def456', 'release_url' => 'https://www.reddit.com/comments/def456/']);
        $credentials = SocialConnection::findOrFail($channel);
        $this->assertSame('reddit-refresh', $credentials->refresh_token);
        $this->assertNotSame('reddit-refresh', $credentials->getRawOriginal('refresh_token'));
        Http::assertSent(fn (Request $request) => $request->url() === $tokenUrl
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'reddit-refresh');
        Http::assertSent(fn (Request $request) => $request->url() === $submitUrl
            && $request->hasHeader('Authorization', 'Bearer renewed')
            && $request->hasHeader('User-Agent', $config['postiz.reddit_user_agent'])
            && $request['kind'] === 'self' && $request['sr'] === 'postiz_test' && $request['flair_id'] === $flair
            && $request['text'] === '**Markdown** test' && $request['title'] === 'Example title');
    }

    private function authorization(array $owner, string $provider): array
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/'.$provider, $params['redirect_uri']);

        return $params;
    }

    private function account(string $email): array
    {
        $account = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $account->getCookie('auth', false)->getValue()];
    }
}

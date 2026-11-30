<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class CommentsSocialProvidersTest extends TestCase
{
    use DatabaseTransactions;

    private const NEYNAR = 'https://api.neynar.com/v2/farcaster/';
    private const ROOT_CAST = '0x1111111111111111111111111111111111111111';
    private const REPLY_CAST = '0x2222222222222222222222222222222222222222';
    private const SIGNER = '0b87fc37-a4d6-4cc7-9d3a-81ac4ac1e70e';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
    }

    public function test_x_replies_to_the_root_post(): void
    {
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.x_oauth_client_id' => 'x-id', 'postiz.x_oauth_client_secret' => 'x-secret',
        ]);
        $base = 'https://api.x.com/2/';
        Http::fake([
            $base.'oauth2/token' => Http::response(['access_token' => 'x-access', 'refresh_token' => 'x-refresh', 'expires_in' => 7200]),
            $base.'users/me' => Http::response(['data' => ['id' => '123', 'username' => 'x_fixture']]),
            $base.'tweets' => Http::sequence()->push(['data' => ['id' => '789']], 201)->push(['data' => ['id' => '790']], 201),
        ]);
        $owner = $this->account('comments-x@example.test');
        $params = $this->authorization($owner, 'x');
        $channel = $this->postJson('/api/integrations/social-connect/x', ['state' => $params['state'], 'code' => 'x-code'], $owner)->assertOk()->json('id');
        $child = $this->thread($owner, $channel, []);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => '790', 'release_url' => 'https://x.com/i/web/status/790']);
        Http::assertSent(fn (Request $request) => $request->url() === $base.'tweets' && $request['text'] === 'Reply'
            && $request['reply'] === ['in_reply_to_tweet_id' => '789']);
    }

    public function test_reddit_comments_on_the_submission(): void
    {
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.reddit_client_id' => 'reddit-id',
            'postiz.reddit_client_secret' => 'reddit-secret', 'postiz.reddit_user_agent' => 'web:postiz-test:1.0 (by /u/example)',
        ]);
        Http::fake([
            'https://www.reddit.com/api/v1/access_token' => Http::response(['access_token' => 'original', 'refresh_token' => 'reddit-refresh', 'expires_in' => 86400]),
            'https://oauth.reddit.com/api/v1/me' => Http::response(['id' => 'abc123', 'name' => 'reddit_fixture']),
            'https://oauth.reddit.com/api/submit' => Http::response(['json' => ['errors' => [], 'data' => ['name' => 't3_def456']]]),
            'https://oauth.reddit.com/api/comment' => Http::response(['json' => ['errors' => [], 'data' => ['things' => [[
                'kind' => 't1', 'data' => ['id' => 'ghi789', 'permalink' => '/r/postiz_test/comments/def456/example_title/ghi789/'],
            ]]]]]),
        ]);
        $owner = $this->account('comments-reddit@example.test');
        $params = $this->authorization($owner, 'reddit');
        $channel = $this->postJson('/api/integrations/social-connect/reddit', ['state' => $params['state'], 'code' => 'reddit-code'], $owner)->assertOk()->json('id');
        $child = $this->thread($owner, $channel, ['title' => 'Example title', 'subreddit' => 'postiz_test']);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => 'ghi789',
            'release_url' => 'https://www.reddit.com/r/postiz_test/comments/def456/example_title/ghi789/']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth.reddit.com/api/comment'
            && $request['thing_id'] === 't3_def456' && $request['text'] === 'Reply' && $request['api_type'] === 'json');
    }

    public function test_lemmy_comments_on_the_post(): void
    {
        $origin = 'https://lemmy.example.test';
        config(['postiz.lemmy_instance_urls' => $origin]);
        Http::fake([
            $origin.'/api/v3/user/login' => Http::response(['jwt' => 'original.jwt.token']),
            $origin.'/api/v3/site' => Http::response(['my_user' => ['local_user_view' => ['person' => ['id' => 123, 'name' => 'member']]]]),
            $origin.'/api/v3/community?*' => Http::response(['community_view' => ['community' => ['id' => 456]]]),
            $origin.'/api/v3/post' => Http::response(['post_view' => ['post' => ['id' => 789]]]),
            $origin.'/api/v3/comment' => Http::response(['comment_view' => ['comment' => ['id' => 1011]]]),
        ]);
        $owner = $this->account('comments-lemmy@example.test');
        $channel = $this->connect($owner, 'lemmy', ['service' => $origin, 'identifier' => 'member', 'password' => 'sample-instance-password'])->assertOk()->json('id');
        $child = $this->thread($owner, $channel, ['title' => 'Community update', 'community' => 'news']);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => '1011', 'release_url' => $origin.'/comment/1011']);
        Http::assertSent(fn (Request $request) => $request->url() === $origin.'/api/v3/comment' && $request['post_id'] === 789
            && $request['content'] === 'Reply' && ! isset($request['parent_id']) && $request->hasHeader('Authorization', 'Bearer original.jwt.token'));
    }

    public function test_moltbook_comments_on_the_post(): void
    {
        $api = 'https://www.moltbook.com/api/v1/';
        $id = '910c0941-7a4d-42ad-96a7-c43190b36149';
        Http::fake([
            $api.'agents/status' => Http::response(['status' => 'claimed']),
            $api.'agents/me' => Http::response(['success' => true, 'agent' => ['id' => $id, 'name' => 'agent_fixture']]),
            $api.'posts' => Http::response(['success' => true, 'post' => ['id' => $id]], 201),
            $api.'posts/'.$id.'/comments' => Http::response(['success' => true, 'comment' => ['id' => 'c-123']], 201),
        ]);
        $owner = $this->account('comments-moltbook@example.test');
        $channel = $this->connect($owner, 'moltbook', ['apiKey' => 'moltbook_fixture'])->assertOk()->json('id');
        $child = $this->thread($owner, $channel, ['title' => 'A community post', 'submolt' => 'builders']);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => 'c-123', 'release_url' => 'https://www.moltbook.com/post/'.$id]);
        Http::assertSent(fn (Request $request) => $request->url() === $api.'posts/'.$id.'/comments'
            && $request['content'] === 'Reply' && ! isset($request['parent_id']) && $request->hasHeader('Authorization', 'Bearer moltbook_fixture'));
    }

    public function test_vk_comments_on_the_wall_post_with_a_photo(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.vk_id' => '1001']);
        Storage::fake('local');
        $api = 'https://api.vk.ru/method/';
        $upload = 'https://pu.vk.com/fixture';
        Http::fake([
            'https://id.vk.ru/oauth2/auth' => fn (Request $request) => Http::response([
                'access_token' => 'original', 'refresh_token' => 'refresh', 'expires_in' => 3600, 'state' => $request['state'],
            ]),
            'https://id.vk.ru/oauth2/user_info' => Http::response(['user' => ['user_id' => 123, 'first_name' => 'VK', 'last_name' => 'Fixture']]),
            $api.'photos.getWallUploadServer' => Http::response(['response' => ['upload_url' => $upload]]),
            $upload => Http::response(['photo' => 'uploaded', 'server' => 234, 'hash' => 'fixture-hash']),
            $api.'photos.saveWallPhoto' => Http::response(['response' => [['id' => 456, 'owner_id' => 123]]]),
            $api.'wall.post' => Http::response(['response' => ['post_id' => 789]]),
            $api.'wall.createComment' => Http::response(['response' => ['comment_id' => 1011]]),
        ]);
        $owner = $this->account('comments-vk@example.test');
        $params = $this->authorization($owner, 'vk');
        $channel = $this->postJson('/api/integrations/social-connect/vk', ['state' => $params['state'], 'code' => 'fixture-code&&&&device-1'], $owner)
            ->assertOk()->json('id');
        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('vk.png')])->assertCreated()->json('id');
        $child = $this->thread($owner, $channel, [], [['id' => $image]]);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => '1011', 'release_url' => 'https://vk.com/wall123_789?reply=1011']);
        Http::assertSent(fn (Request $request) => $request->url() === $api.'wall.createComment' && $request['owner_id'] === '123'
            && $request['post_id'] === '789' && $request['message'] === 'Reply' && $request['attachments'] === 'photo123_456');
    }

    public function test_farcaster_replies_to_the_root_cast(): void
    {
        config(['postiz.neynar_secret_key' => 'fixture-neynar-key']);
        Http::fake([
            self::NEYNAR.'signer/?*' => Http::response(['status' => 'approved', 'signer_uuid' => self::SIGNER, 'fid' => 123]),
            self::NEYNAR.'user/bulk/?fids=123' => Http::response(['users' => [['fid' => 123, 'username' => 'fixture']]]),
            self::NEYNAR.'cast/' => Http::sequence()
                ->push(['success' => true, 'cast' => ['hash' => self::ROOT_CAST, 'author' => ['fid' => 123, 'username' => 'fixture']]])
                ->push(['success' => true, 'cast' => ['hash' => self::REPLY_CAST, 'author' => ['fid' => 123, 'username' => 'fixture']]]),
        ]);
        $owner = $this->account('comments-farcaster@example.test');
        $channel = $this->connect($owner, 'wrapcast', ['signerUuid' => self::SIGNER])->assertOk()->json('id');
        $child = $this->thread($owner, $channel, ['channel' => 'farcaster', 'embed1' => 'https://example.test/article']);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => self::REPLY_CAST, 'release_url' => 'https://farcaster.xyz/fixture/'.self::REPLY_CAST]);
        Http::assertSent(fn (Request $request) => $request->url() === self::NEYNAR.'cast/' && $request['text'] === 'Reply'
            && $request['parent'] === self::ROOT_CAST && ! isset($request['channel_id']) && ! isset($request['embeds']));
    }

    /** Schedules a root post with one comment five minutes later, publishes both and returns the comment id. */
    private function thread(array $owner, string $channel, array $settings, array $commentImages = []): string
    {
        $payload = ['type' => 'schedule', 'date' => now()->addMinute()->toISOString(), 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => $settings,
            'value' => [['content' => 'Root'], ['content' => 'Reply', 'delay' => 5, 'image' => $commentImages]],
        ]]];
        $root = $this->postJson('/api/posts', $payload, $owner)->assertOk()->json('0.id');
        $this->travel(2)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($root));
        $child = Post::where('parent_post_id', $root)->firstOrFail()->id;
        $job = DB::table('scheduled_publish_jobs')->where('post_id', $child)->first();
        $this->assertNotNull($job);
        $this->assertTrue(Carbon::parse($job->available_at)->equalTo(now()->addMinutes(5)));
        $this->travel(6)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($child));

        return $child;
    }

    private function authorization(array $owner, string $provider): array
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        return $params;
    }

    private function connect(array $owner, string $provider, array $credentials): \Illuminate\Testing\TestResponse
    {
        $state = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', true)->json('url');

        return $this->postJson('/api/integrations/social-connect/'.$provider, $credentials + ['state' => $state], $owner);
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }
}

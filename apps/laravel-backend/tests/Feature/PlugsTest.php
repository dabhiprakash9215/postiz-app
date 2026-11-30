<?php

namespace Tests\Feature;

use App\Models\ExistingPlugData;
use App\Models\Organization;
use App\Models\SocialConnection;
use App\Social\Plugs\BlueskyPlugs;
use App\Social\Plugs\LinkedInPagePlugs;
use App\Social\Plugs\LinkedInPlugs;
use App\Social\Plugs\Plugs;
use App\Social\Plugs\ThreadsPlugs;
use App\Social\Plugs\XPlugs;
use App\Social\PublishException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PlugsTest extends TestCase
{
    use DatabaseTransactions;

    private const POST_URN = 'urn:li:share:7001';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.linkedin_client_id' => 'li-id', 'postiz.linkedin_client_secret' => 'li-secret', 'postiz.linkedin_page_enabled' => true,
            'postiz.threads_app_id' => 'threads-app', 'postiz.threads_app_secret' => 'threads-secret',
            'postiz.x_oauth_client_id' => 'x-id', 'postiz.x_oauth_client_secret' => 'x-secret',
            'plugs.disable_x_analytics' => false,
        ]);
        $this->organization = Organization::create(['name' => 'Plugs']);
    }

    public function test_the_registry_lists_the_nestjs_plugs_of_each_provider(): void
    {
        $plugs = app(Plugs::class);
        $this->assertSame(['x-autoRepostPost', 'x-autoPlugPost'], array_column($plugs->find('x')->plugs(), 'identifier'));
        $this->assertSame(['x-repost-post-users' => 'repostPostUsers'], $plugs->find('x')->internalPlugs());
        $this->assertSame(['bluesky-autoRepostPost', 'bluesky-autoPlugPost'], array_column($plugs->find('bluesky')->plugs(), 'identifier'));
        $this->assertSame(['threads-autoPlugPost'], array_column($plugs->find('threads')->plugs(), 'identifier'));
        $this->assertSame(['linkedin-page-autoRepostPost', 'linkedin-page-autoPlugPost'], array_column($plugs->find('linkedin-page')->plugs(), 'identifier'));
        $this->assertSame([], $plugs->find('linkedin')->plugs());
        $this->assertSame(['linkedin-add-comment', 'linkedin-repost-post-users'], array_keys($plugs->find('linkedin-page')->internalPlugs()));
        $this->assertSame([21600, 3], [$plugs->find('x')->plugs()['autoPlugPost']['every'], $plugs->find('x')->plugs()['autoPlugPost']['runs']]);
        $this->assertNull($plugs->find('mastodon'));

        config(['plugs.disable_x_analytics' => true]);
        $this->assertSame([], $plugs->find('x')->plugs());
    }

    public function test_linkedin_page_plugs_wait_for_the_likes_and_act_once(): void
    {
        $page = $this->channel('linkedin-page', '555');
        $likes = 'https://api.linkedin.com/v2/socialActions/'.rawurlencode(self::POST_URN);
        Http::fake([
            $likes => Http::sequence()->push(['likesSummary' => ['totalLikes' => 2]])->whenEmpty(Http::response(['likesSummary' => ['totalLikes' => 9]])),
            'https://api.linkedin.com/rest/posts' => Http::response([], 201),
            $likes.'/comments' => Http::response(['object' => self::POST_URN], 201),
        ]);
        $plugs = app(LinkedInPagePlugs::class);

        $this->assertFalse($plugs->autoRepostPost($page, self::POST_URN, ['likesAmount' => '5']));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        $this->assertTrue($plugs->autoRepostPost($page, self::POST_URN, ['likesAmount' => '5']));
        $this->assertTrue($plugs->autoRepostPost($page, self::POST_URN, ['likesAmount' => '5']), 'A repeated run finds the marker.');
        $reshares = Http::recorded(fn (Request $request) => $request->url() === 'https://api.linkedin.com/rest/posts');
        $this->assertCount(1, $reshares);
        [$reshare] = $reshares->first();
        $this->assertSame('urn:li:organization:555', $reshare['author']);
        $this->assertSame(['parent' => self::POST_URN], $reshare['reshareContext']);
        $this->assertTrue($reshare->hasHeader('Authorization', 'Bearer linkedin-page-access-555'));
        $this->assertTrue($reshare->hasHeader('X-Restli-Protocol-Version', '2.0.0'));

        $this->assertTrue($plugs->autoPlugPost($page, self::POST_URN, ['likesAmount' => '5', 'post' => '<p>Join #us</p>']));
        Http::assertSent(fn (Request $request) => $request->url() === $likes.'/comments' && $request['actor'] === 'urn:li:organization:555'
            && $request['object'] === self::POST_URN && $request['message'] === ['text' => 'Join \#us']);
        $this->assertSame(['autoPlugPost', 'autoRepostPost'], ExistingPlugData::query()->orderBy('method_name')->pluck('method_name')->all());

        $this->expectException(PublishException::class);
        $plugs->autoRepostPost($page, '../admin', ['likesAmount' => '1']);
    }

    public function test_linkedin_post_plugs_comment_and_repost_as_the_other_account(): void
    {
        $original = $this->channel('linkedin-page', '555');
        $member = $this->channel('linkedin', 'member-1');
        Http::fake([
            'https://api.linkedin.com/rest/socialActions/*' => Http::response(['object' => self::POST_URN], 201),
            'https://api.linkedin.com/rest/posts' => Http::sequence()->push(['message' => 'denied'], 403)->push([], 201),
        ]);
        $plugs = app(LinkedInPlugs::class);

        $plugs->addComment($member, $original, self::POST_URN, ['comment' => 'Great post', 'integrations' => [['id' => $member->id]]]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.linkedin.com/rest/socialActions/'.rawurlencode(self::POST_URN).'/comments'
            && $request['actor'] === 'urn:li:person:member-1' && $request['message'] === ['text' => 'Great post']
            && $request->hasHeader('Authorization', 'Bearer linkedin-access-member-1'));

        // A rejected repost releases its marker so the next try can send it.
        try {
            $plugs->repostPostUsers($member, $original, self::POST_URN, []);
            $this->fail('The rejected repost is reported.');
        } catch (PublishException $exception) {
            $this->assertFalse($exception->retryable);
        }
        $this->assertSame(0, ExistingPlugData::query()->where('method_name', 'repostPostUsers')->count());
        $plugs->repostPostUsers($member, $original, self::POST_URN, []);
        $plugs->repostPostUsers($member, $original, self::POST_URN, []);
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->url() === 'https://api.linkedin.com/rest/posts'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.linkedin.com/rest/posts' && $request['author'] === 'urn:li:person:member-1');
    }

    public function test_bluesky_plugs_finish_after_one_run_and_reply_to_the_thread(): void
    {
        $channel = $this->channel('bluesky', 'did:plc:abc123', [
            'app_password' => 'app-password', 'pds_endpoint' => 'https://bsky.social', 'handle' => 'fixture.bsky.social',
        ]);
        $uri = 'at://did:plc:abc123/app.bsky.feed.post/3kpost';
        $thread = fn (int $likes) => ['thread' => ['post' => ['uri' => $uri, 'cid' => 'bafycid', 'likeCount' => $likes]]];
        Http::fake([
            'https://bsky.social/xrpc/app.bsky.feed.getPostThread*' => Http::sequence()->push($thread(1))->whenEmpty(Http::response($thread(50))),
            'https://bsky.social/xrpc/com.atproto.repo.createRecord' => Http::response(['uri' => 'at://x', 'cid' => 'y']),
        ]);
        $plugs = app(BlueskyPlugs::class);

        $this->assertTrue($plugs->autoRepostPost($channel, $uri, ['likesAmount' => '10']), 'Like NestJS, the plug finishes below the likes too.');
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), 'createRecord'));

        $this->assertTrue($plugs->autoPlugPost($channel, $uri, ['likesAmount' => '10', 'post' => '<p>More here</p>']));
        $this->assertTrue($plugs->autoRepostPost($channel, $uri, ['likesAmount' => '10']));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'createRecord') && $request['collection'] === 'app.bsky.feed.post'
            && $request['record']['text'] === 'More here' && $request['record']['reply']['root'] === ['uri' => $uri, 'cid' => 'bafycid']
            && $request->hasHeader('Authorization', 'Bearer bluesky-access-did:plc:abc123'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'createRecord') && $request['collection'] === 'app.bsky.feed.repost'
            && $request['record']['subject'] === ['uri' => $uri, 'cid' => 'bafycid'] && $request['repo'] === 'did:plc:abc123');
    }

    public function test_threads_plug_replies_through_a_published_container(): void
    {
        $channel = $this->channel('threads', '777');
        Http::fake([
            'https://graph.threads.net/v1.0/888/insights*' => Http::response(['data' => [['name' => 'likes', 'values' => [['value' => 4]]]]]),
            'https://graph.threads.net/v1.0/me/threads' => Http::response(['id' => '999']),
            'https://graph.threads.net/v1.0/777/threads_publish*' => Http::response(['id' => '1000']),
        ]);
        $plugs = app(ThreadsPlugs::class);

        $this->assertFalse($plugs->autoPlugPost($channel, '888', ['likesAmount' => '5', 'post' => 'Plug']));
        $this->assertTrue($plugs->autoPlugPost($channel, '888', ['likesAmount' => '4', 'post' => '<p>Plug &amp; more</p>']));
        $this->assertTrue($plugs->autoPlugPost($channel, '888', ['likesAmount' => '4', 'post' => 'Plug']));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.threads.net/v1.0/me/threads'
            && $request['media_type'] === 'TEXT' && $request['text'] === 'Plug & more' && $request['reply_to_id'] === '888');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.threads.net/v1.0/777/threads_publish?creation_id=999');
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_contains($request->url(), 'threads_publish')));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'access_token='));
    }

    public function test_x_repost_by_another_account_ignores_a_failed_repost(): void
    {
        $original = $this->channel('x', '100');
        $other = $this->channel('x', '200');
        Http::fake(['https://api.x.com/2/users/200/retweets' => Http::response(['title' => 'Forbidden'], 403)]);

        app(XPlugs::class)->repostPostUsers($other, $original, '111', []);
        Http::assertSent(fn (Request $request) => $request['tweet_id'] === '111' && $request->hasHeader('Authorization', 'Bearer x-access-200'));
        $this->assertSame(0, ExistingPlugData::query()->count());
    }

    private function channel(string $provider, string $accountId, array $values = []): SocialConnection
    {
        return SocialConnection::query()->create($values + [
            'organization_id' => $this->organization->id, 'provider' => $provider, 'account_id' => $accountId, 'handle' => 'fixture',
            'access_token' => $provider.'-access-'.$accountId, 'refresh_token' => $provider.'-refresh', 'access_expires_at' => now()->addDays(30),
            'credential_version' => (string) Str::uuid(),
        ]);
    }
}

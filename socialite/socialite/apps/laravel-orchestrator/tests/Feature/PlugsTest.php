<?php

namespace Tests\Feature;

use App\Models\AutoPost;
use App\Models\ExistingPlugData;
use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Plug;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Orchestration\SafeUrl;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Runner;
use App\Orchestrator\Plugs\RunAutopost;
use App\Orchestrator\Plugs\AutopostSweep;
use App\Orchestrator\Plugs\Plugs;
use App\Orchestrator\Plugs\StartPlugs;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PlugsTest extends TestCase
{
    use DatabaseTransactions;

    private const X = 'https://api.x.com/2/';

    private const FEED = 'http://93.184.216.34/feed.xml';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 03:00:00', 'UTC'));
        $this->freezeSecond();
        Http::preventStrayRequests();
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.x_oauth_client_id' => 'x-id', 'postiz.x_oauth_client_secret' => 'x-secret',
            'postiz.threads_app_id' => 'threads-app', 'postiz.threads_app_secret' => 'threads-secret',
            'plugs.disable_x_analytics' => false, 'postiz.openai_api_key' => null, 'plugs.feed_max_bytes' => 100000,
        ]);
        $this->organization = Organization::create(['name' => 'Plugs']);
    }

    public function test_post_published_runs_internal_and_global_plugs_in_timeline_order_and_stops_a_finished_plug(): void
    {
        $channel = $this->channel('x', '100');
        $reposter = $this->channel('x', '200');
        $post = $this->publishedPost($channel, '111', [
            'plug--x-repost-post-users--integrations' => [['id' => $reposter->id]],
            'plug--x-repost-post-users--delay' => 60000,
        ]);
        $this->plug($channel, 'autoPlugPost', ['likesAmount' => '10', 'post' => '<p>Thanks &amp; follow</p>']);
        $this->travel(1)->seconds();
        $this->plug($channel, 'autoRepostPost', ['likesAmount' => '5']);
        // Another channel's plug and an inactive one never join the timeline.
        $this->plug($reposter, 'autoRepostPost', ['likesAmount' => '1']);
        Plug::query()->create(['organization_id' => $this->organization->id, 'social_connection_id' => $channel->id, 'plug_function' => 'unknownPlug', 'data' => []]);
        Http::fake([
            self::X.'tweets/111/liking_users' => Http::sequence()->push(['meta' => ['result_count' => 7]])->push(['meta' => ['result_count' => 7]])
                ->push(['meta' => ['result_count' => 12]]),
            self::X.'users/*/retweets' => Http::response(['data' => ['retweeted' => true]]),
            self::X.'tweets' => Http::response(['data' => ['id' => '999']], 201),
        ]);

        $event = Workflows::emit(Workflows::POST_PUBLISHED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->runner()->runOne($event->id);
        $start = OrchestratorJob::query()->where('type', StartPlugs::TYPE)->sole();
        $this->runner()->runOne($start->id);
        $job = OrchestratorJob::query()->where('unique_key', Plugs::TYPE.':'.$post->id)->sole();

        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $items = $job->refresh()->state['items'];
        $this->assertSame([60000, 21600000, 21600000, 43200000, 43200000, 64800000, 64800000], array_column($items, 'delay'));
        $this->assertSame(['internal', 'global', 'global', 'global', 'global', 'global', 'global'], array_column($items, 'type'));
        $this->assertSame([null, 1, 1, 2, 2, 3, 3], array_map(fn ($item) => $item['run'] ?? null, $items));
        $this->assertStringNotContainsString('access', json_encode($job->state), 'The state holds identifiers only.');
        $this->assertTrue($job->available_at->equalTo(now()->addMinute()));

        $this->travel(1)->minutes();
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        Http::assertSent(fn (Request $request) => $request->url() === self::X.'users/200/retweets' && $request['tweet_id'] === '111'
            && $request->hasHeader('Authorization', 'Bearer x-access-200'));
        $this->assertTrue($job->refresh()->available_at->equalTo(now()->addHours(6)));

        // autoPlugPost: 7 of 10 likes, nothing posted.
        $this->travel(6)->hours();
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $this->assertCount(0, Http::recorded(fn (Request $request) => $request->url() === self::X.'tweets'));
        // Each item sleeps its own delay after the previous one, like the Temporal loop.
        $this->assertTrue($job->refresh()->available_at->equalTo(now()->addHours(6)));

        // autoRepostPost: 7 of 5 likes, reposted, its remaining runs are dropped.
        $this->travel(6)->hours();
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        Http::assertSent(fn (Request $request) => $request->url() === self::X.'users/100/retweets' && $request['tweet_id'] === '111');
        $items = $job->refresh()->state['items'];
        $this->assertSame([60000, 21600000, 21600000, 43200000, 64800000], array_column($items, 'delay'));
        $this->assertSame(3, $job->state['at']);

        $this->travel(12)->hours();
        $this->assertSame('completed', $this->runner()->runOne($job->id)['outcome'], 'The plug reached its likes, its last run is dropped.');
        Http::assertSent(fn (Request $request) => $request->url() === self::X.'tweets' && $request['text'] === 'Thanks & follow'
            && $request['reply'] === ['in_reply_to_tweet_id' => '111']);
        $this->assertCount(3, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/liking_users')));
        $this->assertSame(3, ExistingPlugData::query()->count());

        // The event again (a reconciled publish) does not start the timeline twice.
        $again = Workflows::emit(Workflows::POST_PUBLISHED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->runner()->runOne($again->id);
        $this->runner()->runOne(OrchestratorJob::query()->where('type', StartPlugs::TYPE)->where('unique_key', StartPlugs::TYPE.':'.$again->id)->sole()->id);
        $this->assertSame(OrchestratorJob::COMPLETED, $job->refresh()->status);
    }

    public function test_a_reclaimed_step_does_not_repeat_an_action_that_was_already_sent(): void
    {
        $channel = $this->channel('x', '100');
        $post = $this->publishedPost($channel, '111');
        $plug = $this->plug($channel, 'autoRepostPost', ['likesAmount' => '1']);
        Http::fake([self::X.'tweets/111/liking_users' => Http::response(['meta' => ['result_count' => 3]])]);
        $job = Workflows::start(Plugs::TYPE, ['post_id' => $post->id, 'organization_id' => $this->organization->id], Plugs::TYPE.':'.$post->id);
        $this->runner()->runOne($job->id);

        // A worker wrote the marker, sent the repost and died before settling the step.
        ExistingPlugData::query()->create(['social_connection_id' => $channel->id, 'method_name' => 'autoRepostPost', 'value' => '111']);
        OrchestratorJob::query()->whereKey($job->id)->update([
            'status' => OrchestratorJob::RUNNING, 'attempts' => 1, 'lease_id' => (string) Str::uuid(), 'leased_until' => now()->addHours(6)->addMinute(),
        ]);
        $this->travel(362)->minutes();

        $this->assertSame('completed', $this->runner()->runOne($job->id)['outcome']);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/retweets'));
        $this->assertSame(1, ExistingPlugData::query()->count());
        $this->assertNotNull($plug->fresh());
    }

    public function test_transient_errors_retry_an_item_five_times_and_permanent_errors_skip_it(): void
    {
        $channel = $this->channel('x', '100');
        $post = $this->publishedPost($channel, '111');
        $this->plug($channel, 'autoRepostPost', ['likesAmount' => '1']);
        Http::fake([
            self::X.'tweets/111/liking_users' => Http::sequence()->push([], 503)->push([], 503)->push([], 503)->push([], 503)->push([], 503)
                ->whenEmpty(Http::response(['meta' => ['result_count' => 3]])),
            self::X.'users/100/retweets' => Http::sequence()->push(['title' => 'Forbidden'], 403)->push(['data' => ['retweeted' => true]]),
        ]);
        $job = Workflows::start(Plugs::TYPE, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->runner()->runOne($job->id);
        $this->travel(6)->hours();

        for ($try = 1; $try <= 4; $try++) {
            $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
            $this->assertSame([0, $try], [$job->refresh()->state['at'], $job->state['tries']]);
            $this->travel(120)->seconds();
        }
        // The fifth failure skips run 1; run 2 sleeps its own 12 hours.
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame([1, 0], [$job->refresh()->state['at'], $job->state['tries']]);
        $this->assertTrue($job->available_at->equalTo(now()->addHours(12)));

        // A rejected repost is permanent: the item is skipped and the marker is released.
        $this->travel(12)->hours();
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame([2, 0], [$job->refresh()->state['at'], $job->state['tries']]);
        $this->assertSame(0, ExistingPlugData::query()->count());

        $this->travel(18)->hours();
        $this->assertSame('completed', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame(1, ExistingPlugData::query()->count());
    }

    public function test_a_post_without_a_publication_or_from_another_organization_has_no_timeline(): void
    {
        $channel = $this->channel('x', '100');
        $this->plug($channel, 'autoRepostPost', ['likesAmount' => '1']);
        $draft = $this->publishedPost($channel, null, [], 'DRAFT');
        $published = $this->publishedPost($channel, '111');
        $foreign = Organization::create(['name' => 'Other'])->id;

        foreach ([[$draft->id, $this->organization->id], [$published->id, $foreign]] as [$postId, $organizationId]) {
            $job = Workflows::start(Plugs::TYPE, ['post_id' => $postId, 'organization_id' => $organizationId]);
            $this->assertSame('completed', $this->runner()->runOne($job->id)['outcome']);
        }
        Http::assertNothingSent();
    }

    public function test_autopost_creates_drafts_for_a_new_feed_item_once_at_the_next_free_slot(): void
    {
        $x = $this->channel('x', '100');
        $threads = $this->channel('threads', '300');
        $this->channel('x', '400', ['disabled' => true]);
        $taken = $this->publishedPost($x, null, [], 'DRAFT');
        $taken->update(['publish_date' => '2026-12-01 06:40:00']);
        $autopost = $this->autopost(['content' => "New article\nRead it", 'last_url' => 'https://blog.example/old']);
        Http::fake([self::FEED => fn () => Http::response($this->rss(), 200, ['Content-Type' => 'application/rss+xml'])]);

        $job = Workflows::start(RunAutopost::TYPE, ['autopost_id' => $autopost->id, 'organization_id' => $this->organization->id], RunAutopost::TYPE.':'.$autopost->id);
        $this->assertSame('completed', $this->runner()->runOne($job->id)['outcome']);

        $drafts = Post::query()->where('id', '!=', $taken->id)->orderBy('social_connection_id')->get();
        $this->assertEqualsCanonicalizing([$x->id, $threads->id], $drafts->pluck('social_connection_id')->all());
        foreach ($drafts as $draft) {
            $this->assertSame('DRAFT', $draft->state);
            $this->assertSame("New article\n\nRead it\n\nhttps://blog.example/new", $draft->content);
            $this->assertSame('2026-12-01 11:40:00', $draft->publish_date->format('Y-m-d H:i:s'));
            $this->assertDatabaseMissing('scheduled_publish_jobs', ['post_id' => $draft->id]);
        }
        $this->assertSame('https://blog.example/new', $autopost->refresh()->last_url);
        Http::assertSent(fn (Request $request) => $request->url() === self::FEED && $request->hasHeader('User-Agent', 'rss-parser'));

        // The same newest item next hour creates nothing.
        Workflows::start(RunAutopost::TYPE, ['autopost_id' => $autopost->id, 'organization_id' => $this->organization->id], RunAutopost::TYPE.':'.$autopost->id);
        $this->runner()->runOne($job->id);
        $this->assertSame(3, Post::query()->count());

        // Selected channels only, from an Atom feed.
        $selected = $this->autopost(['content' => 'Atom', 'url' => 'http://93.184.216.34/atom.xml', 'integrations' => [['id' => $threads->id]]]);
        Http::fake(['http://93.184.216.34/atom.xml' => fn () => Http::response($this->atom())]);
        $this->runner()->runOne(Workflows::start(RunAutopost::TYPE, ['autopost_id' => $selected->id, 'organization_id' => $this->organization->id])->id);
        $this->assertSame([$threads->id], Post::query()->where('content', 'like', 'Atom%')->pluck('social_connection_id')->all());
        $this->assertSame('https://atom.example/entry-2', $selected->refresh()->last_url);
    }

    public function test_the_sweep_starts_one_run_per_active_autopost(): void
    {
        $active = $this->autopost();
        $this->autopost(['active' => false]);
        $deleted = $this->autopost();
        $deleted->delete();

        $sweep = Workflows::start(AutopostSweep::TYPE, [], AutopostSweep::TYPE);
        $this->runner()->runOne($sweep->id);
        $this->runner()->runOne(Workflows::start(AutopostSweep::TYPE, [], AutopostSweep::TYPE)->id);

        $jobs = OrchestratorJob::query()->where('type', RunAutopost::TYPE)->get();
        $this->assertSame([RunAutopost::TYPE.':'.$active->id], $jobs->pluck('unique_key')->all());
        $this->assertSame(['autopost_id' => $active->id, 'organization_id' => $this->organization->id], $jobs[0]->payload);
    }

    public function test_autopost_rejects_internal_feed_urls_redirects_and_oversized_bodies(): void
    {
        $this->channel('x', '100');
        Http::fake([
            'http://93.184.216.34/redirect' => Http::response('', 302, ['Location' => 'http://10.0.0.5/feed.xml']),
            'http://93.184.216.34/relative' => Http::response('', 301, ['Location' => '/feed.xml']),
            'http://93.184.216.34/feed.xml' => Http::response($this->rss()),
            'http://93.184.216.34/huge' => Http::response(str_repeat('x', 100001)),
            '*' => Http::response($this->rss()),
        ]);
        app()->instance(SafeUrl::class, new class extends SafeUrl
        {
            protected function lookup(string $host): array
            {
                return ['metadata.example' => ['169.254.169.254'], 'mixed.example' => ['93.184.216.34', '10.1.1.1']][$host] ?? [];
            }
        });

        foreach ([
            'http://169.254.169.254/latest/meta-data/', 'http://127.0.0.1/feed', 'http://localhost/feed', 'http://[::1]/feed',
            'http://[::ffff:10.0.0.1]/feed', 'http://0x7f000001/feed', 'file:///etc/passwd', 'gopher://93.184.216.34/',
            'http://metadata.example/feed', 'http://mixed.example/feed', 'http://user:pass@93.184.216.34/feed.xml',
            'http://93.184.216.34/redirect', 'http://93.184.216.34/huge',
        ] as $url) {
            $autopost = $this->autopost(['url' => $url]);
            $this->assertSame('completed', $this->runner()->runOne(Workflows::start(RunAutopost::TYPE, ['autopost_id' => $autopost->id, 'organization_id' => $this->organization->id])->id)['outcome'], $url);
            $this->assertSame('', $autopost->refresh()->last_url, $url);
        }
        $this->assertSame(0, Post::query()->count());
        Http::assertNotSent(fn (Request $request) => ! str_starts_with($request->url(), 'http://93.184.216.34/'));

        // A redirect to a public address is followed after it is checked again.
        $autopost = $this->autopost(['url' => 'http://93.184.216.34/relative']);
        $this->runner()->runOne(Workflows::start(RunAutopost::TYPE, ['autopost_id' => $autopost->id, 'organization_id' => $this->organization->id])->id);
        $this->assertSame('https://blog.example/new', $autopost->refresh()->last_url);
    }

    public function test_autopost_writes_the_text_with_openai_only_when_a_key_is_configured(): void
    {
        $this->channel('x', '100');
        Http::fake([
            self::FEED => fn () => Http::response($this->rss()),
            'https://api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode(['socialMediaPostContent' => "Big news\nToday"])]]]]),
        ]);
        $autopost = $this->autopost(['generate_content' => true]);
        $job = Workflows::start(RunAutopost::TYPE, ['autopost_id' => $autopost->id, 'organization_id' => $this->organization->id], RunAutopost::TYPE.':'.$autopost->id);
        $this->runner()->runOne($job->id);
        $this->assertSame(0, Post::query()->count());
        $this->assertSame('', $autopost->refresh()->last_url, 'The item stays new until the text can be written.');

        config(['postiz.openai_api_key' => 'sk-test']);
        Workflows::start(RunAutopost::TYPE, ['autopost_id' => $autopost->id, 'organization_id' => $this->organization->id], RunAutopost::TYPE.':'.$autopost->id);
        $this->runner()->runOne($job->id);
        $this->assertSame("Big news\n\nToday\n\nhttps://blog.example/new", Post::query()->sole()->content);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.openai.com/')
            && $request->hasHeader('Authorization', 'Bearer sk-test') && str_contains($request['messages'][0]['content'], 'The newest item body'));
    }

    private function rss(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
              <channel><title>Blog</title>
                <item><title>Old</title><link>https://blog.example/old</link><pubDate>Mon, 30 Nov 2026 08:00:00 GMT</pubDate><description>Old body</description></item>
                <item><title>New</title><link>https://blog.example/new</link><pubDate>Tue, 01 Dec 2026 01:00:00 GMT</pubDate>
                  <content:encoded><![CDATA[<p>The newest item body</p>]]></content:encoded></item>
                <item><title>Undated</title><link>https://blog.example/undated</link></item>
              </channel>
            </rss>
            XML;
    }

    private function atom(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <feed xmlns="http://www.w3.org/2005/Atom"><title>Atom</title>
              <entry><title>One</title><link rel="alternate" href="https://atom.example/entry-1"/><updated>2026-11-29T10:00:00Z</updated><summary>One</summary></entry>
              <entry><title>Two</title><link href="https://atom.example/entry-2"/><published>2026-11-30T10:00:00Z</published><content>Two</content></entry>
            </feed>
            XML;
    }

    private function autopost(array $values = []): AutoPost
    {
        return AutoPost::query()->create($values + [
            'organization_id' => $this->organization->id, 'title' => 'Feed', 'content' => 'Feed post', 'url' => self::FEED,
            'last_url' => '', 'active' => true, 'integrations' => [],
        ]);
    }

    private function plug(SocialConnection $channel, string $function, array $fields): Plug
    {
        return Plug::query()->create([
            'organization_id' => $channel->organization_id, 'social_connection_id' => $channel->id, 'plug_function' => $function,
            'data' => array_map(fn ($name, $value) => ['name' => $name, 'value' => $value], array_keys($fields), $fields),
        ]);
    }

    private function publishedPost(SocialConnection $channel, ?string $releaseId, array $settings = [], string $state = 'PUBLISHED'): Post
    {
        return Post::query()->create([
            'organization_id' => $channel->organization_id, 'social_connection_id' => $channel->id, 'group_key' => (string) Str::uuid(),
            'content' => 'Published', 'state' => $state, 'publish_date' => now(), 'published_at' => $releaseId ? now() : null,
            'release_id' => $releaseId, 'provider_settings' => $settings ?: null,
        ]);
    }

    private function channel(string $provider, string $accountId, array $values = []): SocialConnection
    {
        return SocialConnection::query()->create($values + [
            'organization_id' => $this->organization->id, 'provider' => $provider, 'account_id' => $accountId, 'handle' => 'fixture',
            'access_token' => $provider.'-access-'.$accountId, 'refresh_token' => $provider.'-refresh', 'access_expires_at' => now()->addDays(30),
            'credential_version' => (string) Str::uuid(),
        ]);
    }

    private function runner(): Runner
    {
        return app(Runner::class);
    }
}

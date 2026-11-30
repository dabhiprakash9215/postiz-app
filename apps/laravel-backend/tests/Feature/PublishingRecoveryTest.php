<?php

namespace Tests\Feature;

use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Operations\PublishDue;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PublishingRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://api.x.com/2/oauth2/token';
    private const TWEETS = 'https://api.x.com/2/tweets';

    private SocialConnection $channel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        config(['postiz.x_oauth_client_id' => 'x-id', 'postiz.x_oauth_client_secret' => 'x-secret', 'postiz.frontend_url' => 'https://dashboard.example.test']);
        $organization = Organization::create(['name' => 'Recovering']);
        $this->channel = SocialConnection::create([
            'organization_id' => $organization->id, 'provider' => 'x', 'account_id' => '42', 'handle' => 'fixture',
            'access_token' => 'x-access', 'refresh_token' => 'x-refresh', 'access_expires_at' => now()->addHours(2),
            'credential_version' => (string) Str::uuid(),
        ]);
    }

    public function test_a_refused_token_is_renewed_and_the_post_published_on_the_next_attempt(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'x-new', 'refresh_token' => 'x-refresh-new', 'expires_in' => 7200]),
            self::TWEETS => Http::sequence()->push(['title' => 'Unauthorized'], 401)->push(['data' => ['id' => '1001']], 201),
        ]);
        $post = $this->queued('Renew me');

        $this->assertSame('retry', $this->worker()->run($post->id));
        $this->assertSame('x-new', $this->channel->fresh()->access_token);
        $this->assertFalse((bool) $this->channel->fresh()->refresh_needed);
        $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $post->id, 'status' => 'queued', 'attempts' => 1]);

        $this->travel(1)->minutes();
        $this->assertSame('published', $this->worker()->run($post->id));
        $this->assertSame('1001', $post->fresh()->release_id);
        $tweets = Http::recorded(fn (Request $request) => $request->url() === self::TWEETS);
        $this->assertCount(2, $tweets);
        $this->assertSame('Bearer x-new', $tweets->last()[0]->header('Authorization')[0]);
        $this->assertSame(0, $this->events('channel.disconnected'));
        $this->assertSame(1, $this->events('post.root-published'));
        $this->assertSame(1, $this->events('post.published'));
    }

    public function test_a_refused_token_that_cannot_be_renewed_disconnects_the_channel_once(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['error' => 'invalid_grant'], 400),
            self::TWEETS => Http::response(['title' => 'Unauthorized'], 401),
        ]);
        $post = $this->queued('Cannot renew');

        $this->assertSame('failed', $this->worker()->run($post->id));
        $this->assertTrue((bool) $this->channel->fresh()->refresh_needed);
        $this->assertSame('ERROR', $post->fresh()->state);
        $this->assertSame(1, $this->events('channel.disconnected'));
        $this->assertSame(1, $this->events('post.failed'));
    }

    public function test_a_renewal_refused_before_publishing_disconnects_the_channel(): void
    {
        Http::fake([self::TOKEN => Http::response(['error' => 'invalid_grant'], 400)]);
        $this->channel->update(['access_expires_at' => now()->subMinute()]);
        $post = $this->queued('Expired session');

        $this->assertSame('failed', $this->worker()->run($post->id));
        $this->assertTrue((bool) $this->channel->fresh()->refresh_needed);
        $this->assertSame(1, $this->events('channel.disconnected'));
        Http::assertNotSent(fn (Request $request) => $request->url() === self::TWEETS);
    }

    public function test_a_run_publishes_past_one_batch_and_drops_jobs_of_unscheduled_posts(): void
    {
        $id = 2000;
        Http::fake([self::TWEETS => function () use (&$id) {
            return Http::response(['data' => ['id' => (string) $id++]], 201);
        }]);
        $posts = collect(range(1, 12))->map(fn (int $index) => $this->queued('Batch '.$index));
        // A draft whose job was left behind used to stay first in every batch.
        $draft = $this->queued('Back to draft');
        $draft->update(['state' => 'DRAFT']);
        ScheduledPublishJob::query()->whereKey($draft->id)->update(['available_at' => now()->subHour()]);

        $this->assertTrue(app(PublishDue::class)->run(100, 60, fn () => null));

        $this->assertSame(12, Post::query()->whereKey($posts->pluck('id'))->where('state', 'PUBLISHED')->count());
        $this->assertDatabaseMissing('scheduled_publish_jobs', ['post_id' => $draft->id]);
        $this->assertSame('DRAFT', $draft->fresh()->state);
    }

    private function queued(string $content): Post
    {
        $post = Post::create([
            'organization_id' => $this->channel->organization_id, 'social_connection_id' => $this->channel->id,
            'group_key' => Str::random(20), 'content' => $content, 'state' => 'QUEUE', 'publish_date' => now(),
        ]);
        $this->worker()->enqueue($post, now());

        return $post;
    }

    private function worker(): ScheduledPublishing
    {
        return app(ScheduledPublishing::class);
    }

    private function events(string $event): int
    {
        return OrchestratorJob::query()->where('type', 'event:'.$event)->count();
    }
}

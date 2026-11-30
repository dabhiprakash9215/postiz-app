<?php

namespace Tests\Feature;

use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Models\Webhook;
use App\Orchestration\SafeUrl;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Runner;
use App\Orchestrator\Integrations\RefreshToken;
use App\Orchestrator\Integrations\RefreshTokens;
use App\Orchestrator\Integrations\SendWebhooks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class IntegrationsTest extends TestCase
{
    use DatabaseTransactions;

    private const REFRESH = 'https://graph.threads.net/refresh_access_token?*';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.threads_app_id' => 'threads-app', 'postiz.threads_app_secret' => 'threads-secret',
            'postiz.x_oauth_client_id' => 'x-id', 'postiz.x_oauth_client_secret' => 'x-secret',
            'integrations.refresh_lead_seconds' => 86400, 'integrations.refresh_batch' => 50,
        ]);
        $this->organization = Organization::create(['name' => 'Integrations']);
    }

    public function test_the_sweep_starts_one_refresh_per_channel_whose_long_lived_token_expires_soon(): void
    {
        $due = $this->channel('threads', now()->addHours(3));
        $expired = $this->channel('threads', now()->subHour());
        $this->channel('threads', now()->addDays(10));
        $this->channel('threads', now()->addHour(), ['disabled' => true]);
        $this->channel('threads', now()->addHour(), ['access_token' => null]);
        $this->channel('threads', now()->addHour(), ['refresh_needed' => true]);
        $this->channel('threads', now()->addHour(), ['in_between_steps' => true]);
        $this->channel('x', now()->addMinute());

        $this->runSweep();
        $this->runSweep();

        $jobs = OrchestratorJob::query()->where('type', RefreshToken::TYPE)->orderBy('unique_key')->get();
        $this->assertEqualsCanonicalizing([RefreshToken::TYPE.':'.$due->id, RefreshToken::TYPE.':'.$expired->id], $jobs->pluck('unique_key')->all());
        $this->assertSame(['social_connection_id' => $due->id, 'organization_id' => $this->organization->id],
            $jobs->firstWhere('unique_key', RefreshToken::TYPE.':'.$due->id)->payload);
    }

    public function test_a_refresh_rotates_the_token_without_writing_it_anywhere_else(): void
    {
        Http::fake([self::REFRESH => Http::response(['access_token' => 'threads-new', 'expires_in' => 5184000])]);
        $channel = $this->channel('threads', now()->addHours(3));

        $job = $this->refresh($channel);

        $this->assertSame(OrchestratorJob::COMPLETED, $job->status);
        $channel->refresh();
        $this->assertSame('threads-new', $channel->access_token);
        $this->assertTrue($channel->access_expires_at->equalTo(now()->addSeconds(5184000)));
        $this->assertStringNotContainsString('threads-', json_encode($job->only('payload', 'state', 'last_error')));
        $this->assertSame(0, OrchestratorJob::query()->where('type', 'like', Workflows::EVENT_PREFIX.'%')->count());
    }

    public function test_a_refused_token_disconnects_the_channel_and_emits_the_event_once(): void
    {
        Http::fake([self::REFRESH => Http::response(['error' => ['message' => 'Session has expired', 'code' => 190]], 400)]);
        $channel = $this->channel('threads', now()->addHours(3));

        $this->assertSame(OrchestratorJob::COMPLETED, $this->refresh($channel)->status);
        $this->refresh($channel->fresh());

        $this->assertTrue($channel->fresh()->refresh_needed);
        Http::assertSentCount(1);
        $event = OrchestratorJob::query()->where('type', Workflows::EVENT_PREFIX.Workflows::CHANNEL_DISCONNECTED)->sole();
        $this->assertSame($this->organization->id, $event->organization_id);
        $this->assertSame($channel->id, $event->payload['social_connection_id']);
        $this->assertSame($this->organization->id, $event->payload['organization_id']);
        $this->assertStringContainsString('Reconnect', $event->payload['reason']);
        $this->assertStringNotContainsString('threads-access', json_encode($event->payload));

        // The disconnected channel is no longer swept or refreshed.
        $this->runSweep();
        $this->assertSame(1, OrchestratorJob::query()->where('type', RefreshToken::TYPE)->count());
    }

    public function test_a_transient_failure_keeps_the_channel_for_the_next_sweep(): void
    {
        $channel = $this->channel('threads', now()->addHours(3));
        foreach ([Http::response([], 503), fn () => throw new ConnectionException('cURL error 28 for '.self::REFRESH.'access_token=threads-access')] as $response) {
            Http::fake([self::REFRESH => $response]);
            $this->assertSame(OrchestratorJob::COMPLETED, $this->refresh($channel)->status);
            $this->assertSame('threads-access', $channel->fresh()->access_token);
        }
        $this->assertSame(0, OrchestratorJob::query()->where('type', 'like', Workflows::EVENT_PREFIX.'%')->count());
    }

    public function test_a_refresh_after_a_reconnect_or_on_a_locked_channel_changes_nothing(): void
    {
        $channel = $this->channel('threads', now()->addHours(3));
        Http::fake([self::REFRESH => function () use ($channel) {
            $channel->fresh()->update(['access_token' => 'reconnected', 'credential_version' => (string) Str::uuid()]);

            return Http::response(['error' => 'invalid'], 400);
        }]);

        $this->refresh($channel);
        $this->assertSame('reconnected', $channel->fresh()->access_token, 'A reconnect wins over a stale refusal.');
        $this->assertSame(0, OrchestratorJob::query()->where('type', 'like', Workflows::EVENT_PREFIX.'%')->count());

        $lock = \Cache::lock('postiz:oauth-renewal:'.$channel->id, 30);
        $lock->get();
        $this->refresh($channel->fresh());
        $lock->release();
        $this->assertSame('reconnected', $channel->fresh()->access_token);
        Http::assertSentCount(1);
    }

    public function test_webhooks_receive_the_published_post_one_step_each_and_failures_are_skipped(): void
    {
        $this->app->instance(SafeUrl::class, $this->resolver([
            'all.example.com' => ['93.184.216.34'], 'mine.example.com' => ['93.184.216.35'], 'down.example.com' => ['93.184.216.36'],
            'other.example.com' => ['93.184.216.37'], 'rebound.example.com' => ['10.0.0.8'], 'moved.example.com' => ['93.184.216.38'],
        ]));
        Http::fake([
            'https://down.example.com/*' => fn () => throw new ConnectionException('down'),
            'https://moved.example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
            '*' => Http::response('a large body that is never stored', 200),
        ]);
        $publishedAt = now()->toISOString();
        $channel = $this->channel('threads', now()->addDays(30));
        $otherChannel = $this->channel('x', now()->addDays(30));
        $post = Post::create([
            'organization_id' => $this->organization->id, 'social_connection_id' => $channel->id, 'group_key' => 'g1',
            'content' => 'Hello webhooks', 'state' => 'PUBLISHED', 'publish_date' => now(), 'published_at' => now(),
            'release_id' => '555', 'release_url' => 'https://www.threads.com/@fixture/post/1',
        ]);
        $this->webhook('All channels', 'https://all.example.com/hook?secret=s1');
        $this->webhook('Down', 'https://down.example.com/hook', [$channel->id]);
        $this->webhook('Private', 'http://127.0.0.1/hook');
        $this->webhook('Rebinding', 'https://rebound.example.com/hook');
        $this->webhook('Redirect', 'https://moved.example.com/hook');
        $this->webhook('Mine', 'https://mine.example.com/hook', [$channel->id, $otherChannel->id]);
        $this->webhook('Other channel', 'https://other.example.com/hook', [$otherChannel->id]);
        $this->webhook('Deleted', 'https://all.example.com/deleted')->delete();
        Webhook::create(['organization_id' => Organization::create(['name' => 'Elsewhere'])->id, 'name' => 'Foreign', 'url' => 'https://all.example.com/foreign']);

        $event = Workflows::emit(Workflows::POST_PUBLISHED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->runner()->runOne($event->id);
        $job = OrchestratorJob::query()->where('type', SendWebhooks::TYPE)->sole();
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $this->assertCount(6, $job->refresh()->state['pending']);
        Http::assertNothingSent();

        // One delivery per step; a crash after the first resumes with the rest.
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $this->assertCount(5, $job->refresh()->state['pending']);
        $this->assertCount(1, Http::recorded());
        for ($step = 0; $step < 5; $step++) {
            $outcome = $this->runner()->runOne($job->id)['outcome'];
        }
        $this->assertSame('completed', $outcome);

        $urls = collect(Http::recorded())->map(fn (array $pair) => $pair[0]->url())->all();
        $this// The unreachable webhook throws before it is recorded and does not stop the rest.
        ->assertSame(['https://all.example.com/hook?secret=s1', 'https://moved.example.com/hook', 'https://mine.example.com/hook'], $urls);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://mine.example.com/hook' && $request->method() === 'POST'
            && $request->hasHeader('Content-Type', 'application/json')
            && $request->data() === [[
                'id' => $post->id, 'content' => 'Hello webhooks', 'publishDate' => $publishedAt,
                'releaseURL' => 'https://www.threads.com/@fixture/post/1', 'state' => 'PUBLISHED',
                'integration' => ['id' => $channel->id, 'name' => 'fixture', 'providerIdentifier' => 'threads', 'picture' => '/no-picture.jpg', 'type' => 'social'],
            ]]);
        $this->assertSame(OrchestratorJob::COMPLETED, $job->refresh()->status);
        $this->assertNull($job->last_error);
    }

    public function test_a_post_without_matching_webhooks_or_from_another_organization_sends_nothing(): void
    {
        $channel = $this->channel('threads', now()->addDays(30));
        $post = Post::create([
            'organization_id' => $this->organization->id, 'social_connection_id' => $channel->id, 'group_key' => 'g2',
            'content' => 'x', 'state' => 'PUBLISHED', 'publish_date' => now(),
        ]);
        Http::fake();

        $own = Workflows::start(SendWebhooks::TYPE, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->assertSame('completed', $this->runner()->runOne($own->id)['outcome']);
        $this->webhook('All channels', 'https://all.example.com/hook');
        $foreign = Workflows::start(SendWebhooks::TYPE, ['post_id' => $post->id, 'organization_id' => Organization::create(['name' => 'Other'])->id]);
        $this->assertSame('completed', $this->runner()->runOne($foreign->id)['outcome']);
        Http::assertNothingSent();
    }

    private function runSweep(): void
    {
        $sweep = Workflows::start(RefreshTokens::TYPE, [], RefreshTokens::TYPE);
        $this->assertSame('completed', $this->runner()->runOne($sweep->id)['outcome']);
    }

    private function refresh(SocialConnection $channel): OrchestratorJob
    {
        $job = Workflows::start(RefreshToken::TYPE, ['social_connection_id' => $channel->id, 'organization_id' => $channel->organization_id], RefreshToken::TYPE.':'.$channel->id);
        $this->runner()->runOne($job->id);

        return $job->refresh();
    }

    private function channel(string $provider, $expiresAt, array $values = []): SocialConnection
    {
        return SocialConnection::create($values + [
            'organization_id' => $this->organization->id, 'provider' => $provider, 'account_id' => (string) Str::uuid(), 'handle' => 'fixture',
            'access_token' => $provider.'-access', 'refresh_token' => $provider.'-refresh', 'access_expires_at' => $expiresAt,
            'credential_version' => (string) Str::uuid(),
        ]);
    }

    private function webhook(string $name, string $url, array $channels = []): Webhook
    {
        $webhook = Webhook::create(['organization_id' => $this->organization->id, 'name' => $name, 'url' => $url]);
        $webhook->integrations()->attach($channels);
        $this->travel(1)->seconds();

        return $webhook;
    }

    private function resolver(array $hosts): SafeUrl
    {
        return new class($hosts) extends SafeUrl
        {
            public function __construct(private array $hosts) {}

            protected function lookup(string $host): array
            {
                return $this->hosts[$host] ?? [];
            }
        };
    }

    private function runner(): Runner
    {
        return app(Runner::class);
    }
}

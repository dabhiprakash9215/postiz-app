<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Social\Bluesky;
use App\Social\PostPublication;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

class ScheduledPublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const PDS = 'https://scheduled.us-east.host.bsky.network';
    private const DID = 'did:plc:scheduledpilot';

    private int $createAttempts = 0;

    public function test_reschedule_and_cancel_before_publication(): void
    {
        $this->freezeSecond();
        $this->fakeProvider();
        [$owner, $connection] = $this->account('scheduler@example.test');
        [$other] = $this->account('outsider@example.test');

        $this->schedule($owner, $connection, 'Past', now()->subMinute()->toISOString())->assertUnprocessable();
        $response = $this->schedule($owner, $connection, 'Reschedule', now()->addMinute()->toISOString());
        $id = $response->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $cancel = $this->schedule($owner, $connection, 'Cancel', now()->addMinute()->toISOString())->assertOk()->json('0.id');
        $this->getJson('/api/posts/list?state=scheduled', $owner)->assertJsonCount(2, 'posts');
        $this->postJson('/api/posts', ['type' => 'update', 'posts' => [[
            'group' => 'Reschedule', 'integration' => ['id' => $connection->id],
            'value' => [['content' => 'Revised before publishing', 'image' => []]],
        ]]], $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE');

        $this->putJson('/api/posts/'.$id.'/date', ['date' => now()->addHour()->toISOString()], $other)->assertNotFound();
        $this->deleteJson('/api/posts/Cancel', [], $other)->assertNotFound();
        $this->deleteJson('/api/posts/Cancel', [], $owner)->assertOk();
        $this->assertDatabaseMissing('scheduled_publish_jobs', ['post_id' => $cancel]);

        $date = now()->addMinutes(5);
        $this->putJson('/api/posts/'.$id.'/date', ['date' => $date->format('Y-m-d\TH:i:s'), 'action' => 'update'], $owner)
            ->assertOk()->assertJsonPath('publishDate', $date->toISOString());
        $this->assertSame($date->timestamp, ScheduledPublishJob::findOrFail($id)->available_at->timestamp);
        $this->travel(2)->minutes();
        $this->assertSame(0, Artisan::call('postiz:publish-due'));
        Http::assertNothingSent();

        $this->travel(3)->minutes();
        $this->assertSame(0, Artisan::call('postiz:publish-due'));
        $this->assertDatabaseHas('posts', ['id' => $id, 'state' => 'PUBLISHED']);
        $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $id, 'attempts' => 1, 'status' => 'published']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'createRecord') && $request['record']['text'] === 'Revised before publishing');
        $this->assertSame(0, Artisan::call('postiz:publish-status'));
        $this->assertStringContainsString('"staleCron":false', Artisan::output());
    }

    public function test_batch_bound_and_overlap_and_lease_reclamation(): void
    {
        $this->freezeSecond();
        $this->fakeProvider();
        [$headers, $connection] = $this->account('overlap@example.test');
        $time = now()->addMinute()->toISOString();
        $first = $this->schedule($headers, $connection, 'Locked', $time)->assertOk()->json('0.id');
        $second = $this->schedule($headers, $connection, 'BatchA', $time)->assertOk()->json('0.id');
        $third = $this->schedule($headers, $connection, 'BatchB', $time)->assertOk()->json('0.id');

        $this->travel(1)->minutes();
        DB::table('publish_scheduler_activity')->where('id', 1)->update(['last_finished_at' => null]);
        $this->assertSame(1, Artisan::call('postiz:publish-status'));
        $this->assertStringContainsString('"staleCron":true', Artisan::output());
        $post = Post::findOrFail($first);
        app(PostPublication::class)->reserve($post);
        ScheduledPublishJob::findOrFail($first)->update([
            'attempts' => 1, 'status' => 'running', 'lease_id' => $first, 'leased_until' => now()->addMinutes(3),
        ]);
        $key = $post->record_key;
        $this->assertSame('skipped', app(ScheduledPublishing::class)->run($first));
        $this->deleteJson('/api/posts/Locked', [], $headers)->assertConflict();

        $lock = Cache::lock('postiz-publish-due', 240);
        $this->assertTrue($lock->get());
        try {
            $this->assertSame(0, Artisan::call('postiz:publish-due', ['--limit' => 1]));
            $this->assertStringContainsString('already running', Artisan::output());
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }

        $this->assertSame(0, Artisan::call('postiz:publish-due', ['--limit' => 1]));
        $this->assertSame(1, Post::query()->whereKey([$second, $third])->where('state', 'PUBLISHED')->count());
        $this->assertSame(0, Artisan::call('postiz:publish-due', ['--limit' => 1]));
        $this->assertSame(2, Post::query()->whereKey([$second, $third])->where('state', 'PUBLISHED')->count());
        $this->travel(3)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($first));
        $this->assertDatabaseHas('posts', ['id' => $first, 'state' => 'PUBLISHED', 'record_key' => $key]);
        $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $first, 'attempts' => 2]);
    }

    public function test_refresh_and_reconcile_after_provider_timeout(): void
    {
        $this->freezeSecond();
        $this->fakeProvider(timeoutAfterWrite: true);
        [$headers, $connection] = $this->account('refresh@example.test');
        $connection->update(['access_expires_at' => now()->subMinute()]);
        $id = $this->schedule($headers, $connection, 'Timeout', now()->addMinute()->toISOString())->assertOk()->json('0.id');

        $this->travel(1)->minutes();
        $this->assertSame('retry', app(ScheduledPublishing::class)->run($id));
        $this->assertSame('rotated-refresh', $connection->refresh()->refresh_token);
        $this->assertNotSame('rotated-refresh', DB::table('social_connections')->where('id', $connection->id)->value('refresh_token'));
        $this->assertSame('skipped', app(ScheduledPublishing::class)->run($id));
        $this->travel(1)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($id));

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'refreshSession') && $request->hasHeader('Authorization', 'Bearer original-refresh'));
        $this->assertSame(1, $this->createAttempts);
        $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $id, 'attempts' => 2, 'status' => 'published']);
    }

    public function test_rate_limit_delays_and_exhausts_retries(): void
    {
        $this->freezeSecond();
        $this->fakeProvider(rateLimited: true);
        [$headers, $connection] = $this->account('backoff@example.test');
        $id = $this->schedule($headers, $connection, 'RateLimit', now()->addMinute()->toISOString())->assertOk()->json('0.id');
        $another = $this->schedule($headers, $connection, 'SameChannel', now()->addMinute()->toISOString())->assertOk()->json('0.id');

        $this->travel(1)->minutes();
        $publisher = app(ScheduledPublishing::class);
        foreach ([120, 300, 900, 1800] as $delay) {
            $this->assertSame('retry', $publisher->run($id));
            $job = ScheduledPublishJob::findOrFail($id);
            $this->assertSame($delay, $job->available_at->timestamp - now()->timestamp);
            if ($delay === 120) {
                $this->assertSame('deferred', $publisher->run($another));
                $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $another, 'attempts' => 0, 'status' => 'queued']);
                $this->assertSame($job->available_at->timestamp, ScheduledPublishJob::findOrFail($another)->available_at->timestamp);
                $this->assertSame(1, $this->createAttempts);
            }
            $this->assertSame('skipped', $publisher->run($id));
            $this->travelTo($job->available_at);
        }
        $this->assertSame('failed', $publisher->run($id));
        $this->assertSame('skipped', $publisher->run($id));
        $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $id, 'status' => 'failed', 'attempts' => 5]);
        $this->assertDatabaseHas('posts', ['id' => $id, 'state' => 'ERROR']);
        $this->assertSame(1, Artisan::call('postiz:publish-status'));
        $this->assertStringContainsString('"failed":1', Artisan::output());
    }

    public function test_invalid_refresh_token_falls_back_to_app_sign_in_and_disconnect_stops_publication(): void
    {
        $this->freezeSecond();
        $this->fakeProvider(invalidRefresh: true);
        [$headers, $connection] = $this->account('fallback@example.test');
        $connection->update(['access_expires_at' => now()->subMinute()]);
        $date = now()->addMinute()->toISOString();
        $recovered = $this->schedule($headers, $connection, 'Fallback', $date)->assertOk()->json('0.id');
        $blocked = $this->schedule($headers, $connection, 'Blocked', $date)->assertOk()->json('0.id');

        $this->travel(1)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($recovered));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'createSession') && $request['identifier'] === 'scheduled.bsky.social');
        $this->deleteJson('/api/integrations', ['id' => $connection->id], $headers)->assertOk();
        $this->assertSame('failed', app(ScheduledPublishing::class)->run($blocked));
        $this->assertSame(1, $this->createAttempts);
        $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $blocked, 'status' => 'failed', 'attempts' => 1]);
    }

    public function test_diagnostics_find_interrupted_posts_and_queue_incidents_without_retrying(): void
    {
        $this->freezeSecond();
        $this->fakeProvider();
        [, $channel] = $this->account('publish-diagnostics@example.test');
        $posts = [];
        foreach (['interrupted', 'active', 'expired', 'failed'] as $group) {
            $posts[$group] = Post::create([
                'organization_id' => $channel->organization_id, 'social_connection_id' => $channel->id,
                'group_key' => $group, 'content' => 'private test post text', 'state' => $group === 'failed' ? 'ERROR' : 'PUBLISHING',
                'publish_date' => now()->subMinutes(20),
                'publish_started_at' => $group === 'active' ? now() : now()->subMinutes(20),
            ]);
        }
        foreach (['expired' => ScheduledPublishJob::RUNNING, 'failed' => ScheduledPublishJob::FAILED] as $group => $state) {
            ScheduledPublishJob::create([
                'post_id' => $posts[$group]->id, 'status' => $state, 'attempts' => 1,
                'available_at' => now()->subMinutes(20), 'leased_until' => now()->subMinute(),
            ]);
        }
        DB::table('publish_scheduler_activity')->where('id', 1)->update(['last_finished_at' => now()]);

        $this->assertSame(1, Artisan::call('postiz:publish-status'));
        $status = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($status['staleCron']);
        $this->assertSame(1, $status['interruptedImmediate']);

        $this->assertSame(0, Artisan::call('postiz:publish-inspect'));
        $output = Artisan::output();
        $report = collect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['posts'])->keyBy('postId');
        $this->assertArrayHasKey($posts['interrupted']->id, $report);
        $this->assertArrayNotHasKey($posts['active']->id, $report);
        $this->assertSame('running', $report[$posts['expired']->id]['jobState']);
        $this->assertSame('failed', $report[$posts['failed']->id]['jobState']);
        $this->assertStringNotContainsString('private test post text', $output);
        $this->assertStringNotContainsString('original-access', $output);

        $this->assertSame(0, Artisan::call('postiz:publish-inspect', ['--post' => $posts['active']->id]));
        $single = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['posts'];
        $this->assertSame([$posts['active']->id], array_column($single, 'postId'));
        $this->assertSame(1, Artisan::call('postiz:publish-inspect', ['--limit' => 101]));
        $this->assertSame('PUBLISHING', $posts['interrupted']->fresh()->state);
        Http::assertNothingSent();
    }

    private function fakeProvider(bool $timeoutAfterWrite = false, bool $rateLimited = false, bool $invalidRefresh = false): void
    {
        $records = [];
        $reads = 0;
        $xrpc = self::PDS.'/xrpc/';
        Http::preventStrayRequests();
        Http::fake([
            $xrpc.'com.atproto.server.refreshSession' => fn () => $invalidRefresh
                ? Http::response(['error' => 'ExpiredToken'], 400)
                : Http::response($this->mockSession()),
            Bluesky::SERVICE.'/xrpc/com.atproto.server.createSession' => fn () => Http::response($this->mockSession() + [
                'didDoc' => ['service' => [['type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => self::PDS]]],
            ]),
            $xrpc.'com.atproto.repo.createRecord' => function (Request $request) use (&$records, $timeoutAfterWrite, $rateLimited) {
                $this->createAttempts++;
                if ($rateLimited) {
                    return Http::response([], 429, ['Retry-After' => '120']);
                }
                $uri = 'at://'.self::DID.'/app.bsky.feed.post/'.$request['rkey'];
                $records[$request['rkey']] = ['uri' => $uri, 'value' => $request['record']];
                if ($timeoutAfterWrite) {
                    throw new ConnectionException('Simulated connection failure after provider accepted the post');
                }

                return Http::response(['uri' => $uri]);
            },
            $xrpc.'com.atproto.repo.getRecord*' => function (Request $request) use (&$records, &$reads, $timeoutAfterWrite) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
                if ($timeoutAfterWrite && ++$reads === 1) {
                    return Http::response([], 503);
                }

                return isset($records[$query['rkey']]) ? Http::response($records[$query['rkey']]) : Http::response([], 404);
            },
        ]);
    }

    private function mockSession(): array
    {
        $claims = rtrim(strtr(base64_encode(json_encode(['exp' => now()->addHour()->timestamp], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return ['did' => self::DID, 'handle' => 'scheduled.bsky.social', 'accessJwt' => 'header.'.$claims.'.signature', 'refreshJwt' => 'rotated-refresh'];
    }

    private function account(string $email): array
    {
        $register = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Scheduled test workspace', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();
        $headers = ['auth' => $register->getCookie('auth', false)->getValue()];
        $connection = SocialConnection::create([
            'organization_id' => $register->getCookie('showorg', false)->getValue(),
            'provider' => 'bluesky', 'account_id' => self::DID, 'handle' => 'scheduled.bsky.social',
            'app_password' => 'test-abcd-efgh-ijkl', 'pds_endpoint' => self::PDS,
            'access_token' => 'original-access', 'refresh_token' => 'original-refresh', 'access_expires_at' => now()->addHour(),
        ]);

        return [$headers, $connection];
    }

    private function schedule(array $headers, SocialConnection $channel, string $group, string $date): TestResponse
    {
        return $this->postJson('/api/posts', ['type' => 'schedule', 'date' => $date, 'posts' => [[
            'group' => $group, 'integration' => ['id' => $channel->id], 'value' => [['content' => 'Scheduled post', 'image' => []]],
        ]]], $headers);
    }
}

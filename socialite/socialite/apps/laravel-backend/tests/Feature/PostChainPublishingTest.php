<?php

namespace Tests\Feature;

use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class PostChainPublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = '123456:chain-test-token-abcdefghijkl';

    private string $base = 'https://api.telegram.org/bot'.self::TOKEN.'/';

    public function test_comments_publish_in_order_after_their_delay_and_complete_the_root_once(): void
    {
        $this->freezeSecond();
        $this->fakeTelegram(Http::sequence()->push($this->message(81))->push($this->message(82))->push($this->message(83)));
        [$owner, $channel] = $this->channel('chain-order@example.test');
        $root = $this->postJson('/api/posts', $this->payload($channel, 'schedule', [
            ['content' => 'Root'], ['content' => 'First reply'], ['content' => 'Second reply', 'delay' => 5],
        ]), $owner)->assertOk()->json('0.id');
        [$first, $second] = Post::query()->find($root)->comments()->pluck('id');
        $editor = $this->getJson('/api/posts/'.$root, $owner)->assertOk()->assertJsonCount(3, 'posts')
            ->assertJsonPath('posts.1.content', 'First reply')->assertJsonPath('posts.2.delay', 5)->json();
        $this->assertSame($first, $editor['posts'][1]['id']);
        $this->getJson('/api/posts?startDate='.now()->subDay()->toISOString().'&endDate='.now()->addDay()->toISOString(), $owner)
            ->assertOk()->assertJsonCount(1, 'posts');
        $this->getJson('/api/posts/'.$first, $owner)->assertNotFound();

        $worker = app(ScheduledPublishing::class);
        $this->travel(2)->minutes();
        $this->assertSame('skipped', $worker->run($first), 'A comment waits for its parent.');
        $this->assertSame('published', $worker->run($root));
        $this->assertSame(0, $this->events('post.published'));
        $this->assertTrue(ScheduledPublishJob::query()->findOrFail($first)->available_at->equalTo(now()));
        $this->assertSame('published', $worker->run($first));
        $this->assertTrue(ScheduledPublishJob::query()->findOrFail($second)->available_at->equalTo(now()->addMinutes(5)));
        $this->assertSame('skipped', $worker->run($second));
        $this->travel(5)->minutes();
        $this->assertSame('published', $worker->run($second));

        $replies = Http::recorded(fn (Request $request) => $request->url() === $this->base.'sendMessage')->map(fn ($pair) => $pair[0]['reply_to_message_id'] ?? null);
        $this->assertSame([null, 81, 82], $replies->values()->all());
        $this->assertDatabaseHas('posts', ['id' => $second, 'state' => 'PUBLISHED', 'release_id' => '83']);
        $published = OrchestratorJob::query()->where('type', 'event:post.published')->get();
        $this->assertCount(1, $published);
        $this->assertSame($root, $published->first()->payload['post_id']);
    }

    public function test_a_failed_comment_keeps_the_published_root_and_stops_the_chain(): void
    {
        $this->freezeSecond();
        $this->fakeTelegram(Http::sequence()->push($this->message(91))->push(['ok' => false], 400));
        [$owner, $channel] = $this->channel('chain-failure@example.test');
        $root = $this->postJson('/api/posts', $this->payload($channel, 'now', [
            ['content' => 'Root'], ['content' => 'Reply'], ['content' => 'Never sent'],
        ]), $owner)->assertOk()->assertJsonPath('0.state', 'PUBLISHED')->json('0.id');
        [$first, $second] = Post::query()->find($root)->comments()->pluck('id');

        $this->assertSame('failed', app(ScheduledPublishing::class)->run($first));
        $this->assertDatabaseHas('posts', ['id' => $root, 'state' => 'PUBLISHED', 'release_id' => '91']);
        $this->assertStringStartsWith('A comment could not be published', Post::query()->findOrFail($root)->last_error);
        $this->assertDatabaseHas('posts', ['id' => $first, 'state' => 'ERROR']);
        $this->assertDatabaseHas('posts', ['id' => $second, 'state' => 'ERROR']);
        $this->assertDatabaseMissing('scheduled_publish_jobs', ['post_id' => $second]);
        $this->assertSame(0, $this->events('post.published'));
        $failed = OrchestratorJob::query()->where('type', 'event:post.failed')->sole();
        $this->assertSame($root, $failed->payload['post_id']);
    }

    public function test_channels_without_comments_reject_extra_values_and_drafts_round_trip_comments(): void
    {
        $this->fakeTelegram($this->message(1));
        [$owner, $channel] = $this->channel('chain-validation@example.test');
        $pinterest = SocialConnection::query()->findOrFail($channel)->replicate()->fill(['provider' => 'pinterest', 'account_id' => 'pin-1']);
        $pinterest->save();
        $this->postJson('/api/posts', $this->payload($pinterest->id, 'draft', [['content' => 'Pin'], ['content' => 'Comment']]), $owner)
            ->assertUnprocessable()->assertJsonPath('message', 'This channel publishes a single post. Remove the comments to continue.');
        $this->postJson('/api/posts', $this->payload($channel, 'draft', [['content' => 'Root'], ['content' => '']]), $owner)->assertUnprocessable();

        $payload = $this->payload($channel, 'draft', [['content' => 'Root'], ['content' => 'One'], ['content' => 'Two']]);
        $group = $this->postJson('/api/posts', $payload, $owner)->assertOk()->json('0.group');
        $payload['posts'][0]['group'] = $group;
        $payload['posts'][0]['value'] = [['content' => 'Root'], ['content' => 'Only one', 'delay' => 3]];
        $this->postJson('/api/posts', $payload, $owner)->assertOk();
        $this->getJson('/api/posts/group/'.$group, $owner)->assertOk()->assertJsonCount(2, 'posts')
            ->assertJsonPath('posts.1.content', 'Only one')->assertJsonPath('posts.1.delay', 3)->assertJsonPath('posts.1.state', 'DRAFT');
        $this->assertSame(2, Post::query()->where('social_connection_id', $channel)->count());
        $this->deleteJson('/api/posts/'.$group, [], $owner)->assertOk();
        $this->assertSame(0, Post::query()->where('social_connection_id', $channel)->count());
    }

    public function test_repeat_posts_queue_a_new_occurrence_and_a_stale_anchor_rolls_forward(): void
    {
        $this->freezeSecond();
        $this->fakeTelegram(Http::sequence()->push($this->message(5))->push($this->message(6)));
        [$owner, $channel] = $this->channel('chain-repeat@example.test');
        $date = now()->addMinute();
        $root = $this->postJson('/api/posts', $this->payload($channel, 'schedule', [['content' => 'Weekly'], ['content' => 'Weekly reply']]) + [
            'date' => $date->toISOString(), 'inter' => 7,
        ], $owner)->assertOk()->json('0.id');
        $this->getJson('/api/posts/'.$root, $owner)->assertJsonPath('posts.0.intervalInDays', 7);
        $worker = app(ScheduledPublishing::class);
        $this->travel(2)->minutes();
        $this->assertSame('published', $worker->run($root));
        $this->assertSame('published', $worker->run(Post::query()->findOrFail($root)->comments()->first()->id));

        $next = Post::query()->whereNull('parent_post_id')->where('social_connection_id', $channel)->where('state', 'QUEUE')->sole();
        $this->assertNotSame($root, $next->id);
        $this->assertNull($next->record_key);
        $this->assertSame(7, $next->interval_in_days);
        $this->assertTrue($next->publish_date->equalTo($date->copy()->addDays(7)));
        $this->assertTrue(ScheduledPublishJob::query()->findOrFail($next->id)->available_at->equalTo($next->publish_date));
        $this->assertSame('Weekly reply', $next->comments()->sole()->content);
        $this->assertDatabaseHas('posts', ['id' => $root, 'state' => 'PUBLISHED', 'release_id' => '5']);

        // A fresh start three days after a missed slot waits for the next one.
        $anchor = now()->subDays(3);
        $next->update(['publish_date' => $anchor]);
        ScheduledPublishJob::query()->whereKey($next->id)->update(['available_at' => $anchor]);
        $this->assertSame('deferred', $worker->run($next->id));
        $this->assertTrue($next->refresh()->publish_date->equalTo($anchor->copy()->addDays(7)));
        $this->assertTrue($next->comments()->sole()->publish_date->equalTo($next->publish_date));
        $this->assertTrue(ScheduledPublishJob::query()->findOrFail($next->id)->available_at->equalTo($next->publish_date));
        $this->assertNull($next->record_key);
    }

    public function test_refresh_needed_and_a_refused_token_stop_publishing_and_disconnect_the_channel(): void
    {
        $this->freezeSecond();
        $this->fakeTelegram(Http::response(['ok' => false], 401));
        [$owner, $channel] = $this->channel('chain-disconnect@example.test');
        $date = ['date' => now()->addMinute()->toISOString()];
        $first = $this->postJson('/api/posts', $this->payload($channel, 'schedule', [['content' => 'One']]) + $date, $owner)->json('0.id');
        $second = $this->postJson('/api/posts', $this->payload($channel, 'schedule', [['content' => 'Two']]) + $date, $owner)->json('0.id');
        $worker = app(ScheduledPublishing::class);
        $this->travel(2)->minutes();

        $this->assertSame('failed', $worker->run($first));
        $this->assertTrue(SocialConnection::query()->findOrFail($channel)->refresh_needed);
        $event = OrchestratorJob::query()->where('type', 'event:channel.disconnected')->sole();
        $this->assertSame($channel, $event->payload['social_connection_id']);
        $this->assertArrayNotHasKey('access_token', $event->payload);
        $this->assertSame('failed', $worker->run($second));
        $this->assertDatabaseHas('posts', ['id' => $second, 'state' => 'ERROR', 'last_error' => 'Refresh channel needed']);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === $this->base.'sendMessage'));
        $this->getJson('/api/integrations/list', $owner)->assertOk()->assertJsonPath('integrations.0.refreshNeeded', true);
        $this->postJson('/api/posts', $this->payload($channel, 'draft', [['content' => 'Three']]), $owner)->assertConflict();
    }

    public function test_pending_checks_poll_without_publishing_then_give_up_as_unconfirmed(): void
    {
        $this->freezeSecond();
        $this->fakeTelegram($this->message(1));
        [$owner, $channel] = $this->channel('chain-pending@example.test');
        $post = $this->postJson('/api/posts', $this->payload($channel, 'schedule', [['content' => 'Pending']]) + ['date' => now()->addMinute()->toISOString()], $owner)->json('0.id');
        $publication = new class extends \App\Social\PostPublication
        {
            public function __construct() {}

            public function reserve(Post $post): bool
            {
                $post->update(['state' => 'PUBLISHING', 'publish_started_at' => now()]);

                return false;
            }

            public function attempt(Post $post, bool $retry): array
            {
                return ['error' => 'Still processing.', 'retryable' => true, 'retryAfter' => 0, 'pending' => true];
            }
        };
        $worker = new ScheduledPublishing($publication);
        $this->travel(2)->minutes();
        for ($check = 1; $check < 30; $check++) {
            $this->assertSame('retry', $worker->run($post));
            $job = ScheduledPublishJob::query()->findOrFail($post);
            $this->assertSame([0, $check], [$job->attempts, $job->pending_checks]);
            $this->travel(1)->minutes();
        }
        $this->assertSame('failed', $worker->run($post));
        $this->assertStringStartsWith('Could not confirm the post status', Post::query()->findOrFail($post)->last_error);
    }

    public function test_a_provider_queue_at_its_concurrency_limit_waits(): void
    {
        $this->freezeSecond();
        $this->fakeTelegram($this->message(7));
        [$owner, $channel] = $this->channel('chain-concurrency@example.test');
        $date = ['date' => now()->addMinute()->toISOString()];
        $ids = [];
        foreach (range(1, 4) as $index) {
            $ids[] = $this->postJson('/api/posts', $this->payload($channel, 'schedule', [['content' => 'Post '.$index]]) + $date, $owner)->json('0.id');
        }
        $this->travel(2)->minutes();
        // Telegram's maxConcurrentJob is 3.
        ScheduledPublishJob::query()->whereKey(array_slice($ids, 0, 3))->update([
            'status' => ScheduledPublishJob::RUNNING, 'lease_id' => (string) Str::uuid(), 'leased_until' => now()->addMinutes(3),
        ]);
        $worker = app(ScheduledPublishing::class);
        $this->assertSame('busy', $worker->run($ids[3]));
        $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $ids[3], 'status' => 'queued', 'attempts' => 0]);
        ScheduledPublishJob::query()->whereKey($ids[0])->update(['status' => ScheduledPublishJob::PUBLISHED, 'lease_id' => null, 'leased_until' => null]);
        // The busy job stepped aside for 15 seconds so other providers go first.
        $this->assertSame('skipped', $worker->run($ids[3]));
        $this->travel(15)->seconds();
        $this->assertSame('published', $worker->run($ids[3]));
    }

    private function events(string $event): int
    {
        return OrchestratorJob::query()->where('type', 'event:'.$event)->count();
    }

    private function fakeTelegram(mixed $send): void
    {
        Http::preventStrayRequests();
        Http::fake([
            $this->base.'getChat' => Http::response(['ok' => true, 'result' => ['id' => -1001234567890, 'type' => 'channel', 'title' => 'News']]),
            $this->base.'getMe' => Http::response(['ok' => true, 'result' => ['id' => 123456]]),
            $this->base.'getChatMember' => Http::response(['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]]),
            $this->base.'sendMessage' => $send,
        ]);
    }

    private function message(int $id): array
    {
        return ['ok' => true, 'result' => ['message_id' => $id, 'chat' => ['username' => 'example_news']]];
    }

    private function channel(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Chain test', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();
        $owner = ['auth' => $response->getCookie('auth', false)->getValue()];
        $state = $this->getJson('/api/integrations/social/telegram', $owner)->assertOk()->json('url');
        $id = $this->postJson('/api/integrations/social-connect/telegram', ['state' => $state, 'chat' => '@example_news', 'token' => self::TOKEN], $owner)->assertOk()->json('id');

        return [$owner, $id];
    }

    private function payload(string $channel, string $type, array $values): array
    {
        return ['type' => $type, 'posts' => [['integration' => ['id' => $channel], 'value' => $values]]]
            + ($type === 'schedule' ? ['date' => now()->addMinute()->toISOString()] : []);
    }
}

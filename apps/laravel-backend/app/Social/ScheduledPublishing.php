<?php

namespace App\Social;

use App\Admin\ConsoleSettings;
use App\Ai\AiScheduledPosts;
use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Orchestration\Workflows;
use App\Services\Billing\RazorpayBilling;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ScheduledPublishing
{
    private const MAX_ATTEMPTS = 5;
    private const LEASE_SECONDS = 180;
    private const BACKOFF = [60, 300, 900, 1800];

    // NestJS polls a pending post 90 times 20 seconds apart; the cron polls
    // every minute for the same ~30 minutes.
    private const MAX_PENDING_CHECKS = 30;
    private const PENDING_DELAY = 60;

    // NestJS REANCHOR_GRACE_MS: a repeat post later than this is a stale anchor.
    private const REANCHOR_GRACE_SECONDS = 7200;

    // NestJS maxConcurrentJob of each provider task queue (the identifier up
    // to the first dash, so instagram-standalone shares the instagram queue).
    private const CONCURRENCY = [
        'bluesky' => 6, 'mastodon' => 10, 'discord' => 5, 'telegram' => 3, 'slack' => 10,
        'devto' => 3, 'hashnode' => 3, 'wordpress' => 8, 'listmonk' => 100, 'medium' => 3,
        'linkedin' => 8, 'facebook' => 500, 'threads' => 20, 'instagram' => 400, 'x' => 10,
        'reddit' => 1, 'pinterest' => 10, 'tumblr' => 3, 'youtube' => 200, 'tiktok' => 10000,
        'lemmy' => 3, 'moltbook' => 100, 'twitch' => 5, 'kick' => 3, 'vk' => 5, 'gmb' => 3,
        'whop' => 3, 'wrapcast' => 3, 'dribbble' => 3, 'nostr' => 5,
    ];

    public function __construct(private PostPublication $publication) {}

    // Call while holding the post row lock.
    public function enqueue(Post $post, DateTimeInterface $date): void
    {
        ScheduledPublishJob::query()->updateOrCreate(['post_id' => $post->id], [
            'status' => ScheduledPublishJob::QUEUED, 'available_at' => $date,
            'attempts' => 0, 'pending_checks' => 0, 'lease_id' => null, 'leased_until' => null, 'last_error' => null,
        ]);
        // Comments follow their root, so only a root's schedule is announced
        // (publish reminders, Google Calendar and Sheets).
        if ($post->parent_post_id === null) {
            Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $post->organization_id, 'user_id' => $post->created_by_user_id]);
        }
    }

    public function run(string $postId): string
    {
        $claim = DB::transaction(function () use ($postId): ?array {
            $post = Post::query()->lockForUpdate()->find($postId);
            $job = $post ? ScheduledPublishJob::query()->due()->lockForUpdate()->find($postId) : null;
            if (! $job) {
                return null;
            }
            if (! in_array($post->state, ['QUEUE', 'PUBLISHING'], true)) {
                // The post left the schedule (a draft, or already settled): a due job
                // would otherwise stay first in every batch forever.
                $job->delete();

                return null;
            }

            if (! app(RazorpayBilling::class)->allows($post->organization_id)) {
                $job->update([
                    'status' => ScheduledPublishJob::QUEUED,
                    'available_at' => now()->addMinutes(15),
                    'lease_id' => null,
                    'leased_until' => null,
                ]);

                return ['outcome' => 'deferred', 'attempts' => $job->attempts];
            }

            if ($job->attempts >= self::MAX_ATTEMPTS) {
                $this->fail($post, $job, 'A worker stopped during the last attempt. Check the post before retrying.');

                return ['outcome' => 'failed', 'attempts' => $job->attempts];
            }

            $channel = $post->connection;
            if ($channel->refresh_needed || $channel->disabled) {
                $job->attempts++;
                $this->fail($post, $job, $channel->refresh_needed ? 'Refresh channel needed' : 'Channel disabled');

                return ['outcome' => 'failed', 'attempts' => $job->attempts];
            }
            if ($channel->publish_blocked_until?->isFuture()) {
                $job->update([
                    'status' => ScheduledPublishJob::QUEUED, 'available_at' => $channel->publish_blocked_until,
                    'lease_id' => null, 'leased_until' => null,
                ]);
                $post->update(['state' => 'QUEUE']);

                return ['outcome' => 'deferred', 'attempts' => $job->attempts];
            }

            // A post that AI writes waits for its content (bounded), or fails
            // when neither the AI nor a previous post could provide it.
            $hold = app(AiScheduledPosts::class)->gate($post);
            if (isset($hold['fail'])) {
                $job->attempts++;
                $this->fail($post, $job, $hold['fail']);

                return ['outcome' => 'failed', 'attempts' => $job->attempts];
            }
            if (isset($hold['defer'])) {
                $job->update([
                    'status' => ScheduledPublishJob::QUEUED, 'available_at' => now()->addSeconds($hold['defer']),
                    'lease_id' => null, 'leased_until' => null,
                ]);
                $post->update(['state' => 'QUEUE']);

                return ['outcome' => 'deferred', 'attempts' => $job->attempts];
            }

            // A fresh start of a stale repeat post waits for the next slot of its grid.
            if ($post->interval_in_days && $post->parent_post_id === null && $post->record_key === null && $job->attempts === 0
                && $post->publish_date->lt(now()->subSeconds(self::REANCHOR_GRACE_SECONDS))) {
                $date = $this->reanchor($post->publish_date, $post->interval_in_days);
                $post->update(['publish_date' => $date]);
                $post->comments(lock: true)->each->update(['publish_date' => $date]);
                $job->update(['status' => ScheduledPublishJob::QUEUED, 'available_at' => $date, 'lease_id' => null, 'leased_until' => null]);

                return ['outcome' => 'deferred', 'attempts' => $job->attempts];
            }

            if ($job->status === ScheduledPublishJob::QUEUED && $this->saturated($channel->provider)) {
                // Step aside so the posts of other providers in the batch go first.
                $job->update(['available_at' => now()->addSeconds(15)]);

                return ['outcome' => 'busy', 'attempts' => $job->attempts];
            }

            $retry = $this->publication->reserve($post);
            $job->update([
                'status' => ScheduledPublishJob::RUNNING, 'attempts' => $job->attempts + 1,
                'lease_id' => (string) Str::uuid(), 'leased_until' => now()->addSeconds(self::LEASE_SECONDS),
            ]);

            return ['post' => $post, 'job' => $job, 'retry' => $retry, 'attempts' => $job->attempts];
        }, attempts: 3);

        if ($claim === null) {
            return 'skipped';
        }
        $outcome = $claim['outcome'] ?? null;
        if ($outcome === null) {
            $result = $this->publication->attempt($claim['post'], $claim['retry']);
            $outcome = $this->settle($claim['job'], $result);
        }

        Log::info('Scheduled publishing attempt finished', [
            'job_id' => $postId, 'post_id' => $postId, 'attempt' => $claim['attempts'], 'outcome' => $outcome,
        ]);

        return $outcome;
    }

    /**
     * Continues the chain after $post published: the next comment is queued
     * after its delay, and the last link completes the publication of the
     * root (NestJS postWorkflowV112 posting postsList in order). Call inside
     * the transaction that marked $post published, holding its row lock.
     */
    public function advance(Post $post): void
    {
        if ($post->parent_post_id === null) {
            // NestJS notifies right after the root publishes, before the comments.
            Workflows::emit(Workflows::POST_ROOT_PUBLISHED, ['post_id' => $post->id, 'organization_id' => $post->organization_id]);
        }
        $next = Post::query()->where('parent_post_id', $post->id)->lockForUpdate()->first();
        if ($next && ! $next->publicationComplete()) {
            $next->update(['state' => 'QUEUE', 'last_error' => null]);
            $this->enqueue($next, now()->addMinutes($next->delay));

            return;
        }

        $root = $post->parent_post_id === null ? $post : $post->ancestors()->first();
        Workflows::emit(Workflows::POST_PUBLISHED, ['post_id' => $root->id, 'organization_id' => $root->organization_id]);
        $this->repeat($root);
    }

    /**
     * Records a failed link. A failed comment leaves the published root and
     * its receipt in place (a retry of the root must never post it twice),
     * notes the failure on it and stops the rest of the chain.
     */
    public function failChain(Post $post, string $error): void
    {
        $root = $post;
        if ($post->parent_post_id !== null) {
            $root = $post->ancestors()->first();
            Post::query()->whereKey($root->id)->update(['last_error' => Str::limit('A comment could not be published: '.$error, 250)]);
            foreach ($post->comments(lock: true) as $comment) {
                if (! $comment->publicationComplete()) {
                    $comment->update(['state' => 'ERROR', 'last_error' => 'An earlier comment of this post failed.']);
                    ScheduledPublishJob::query()->whereKey($comment->id)->delete();
                }
            }
        }
        Workflows::emit(Workflows::POST_FAILED, ['post_id' => $root->id, 'organization_id' => $root->organization_id, 'failed_post_id' => $post->id]);
    }

    private function settle(ScheduledPublishJob $claim, array $result): string
    {
        return DB::transaction(function () use ($claim, $result): string {
            $post = Post::query()->lockForUpdate()->find($claim->post_id);
            $job = $post ? ScheduledPublishJob::query()->lockForUpdate()->find($claim->post_id) : null;
            if (! $job || $job->status !== ScheduledPublishJob::RUNNING || $job->lease_id !== $claim->lease_id) {
                return 'skipped';
            }

            if (isset($result['receipt'])) {
                $post->update($this->publication->published($result['receipt']));
                $job->update([
                    'status' => ScheduledPublishJob::PUBLISHED, 'lease_id' => null, 'leased_until' => null, 'last_error' => null,
                ]);
                $this->advance($post);

                return 'published';
            }

            // The provider accepted the post and is processing it: check again
            // without spending a publishing attempt, then give up as unconfirmed
            // instead of publishing a possibly live post again.
            if ($result['pending'] ?? false) {
                if ($job->pending_checks + 1 >= self::MAX_PENDING_CHECKS) {
                    $this->fail($post, $job, 'Could not confirm the post status. Check the channel before posting it again.');

                    return 'failed';
                }
                $job->update([
                    'status' => ScheduledPublishJob::QUEUED, 'available_at' => now()->addSeconds(max(self::PENDING_DELAY, $result['retryAfter'])),
                    'attempts' => $job->attempts - 1, 'pending_checks' => $job->pending_checks + 1,
                    'lease_id' => null, 'leased_until' => null, 'last_error' => $result['error'],
                ]);
                $post->update(['state' => 'QUEUE', 'last_error' => $result['error']]);

                return 'retry';
            }

            if (! $result['retryable'] || $job->attempts >= self::MAX_ATTEMPTS
                || ($result['retryAfter'] > 0 && ! app(ConsoleSettings::class)->enabled('autoRetry'))) {
                $this->fail($post, $job, $result['error']);

                return 'failed';
            }

            $delay = max(self::BACKOFF[$job->attempts - 1], $result['retryAfter']);
            $job->update([
                'status' => ScheduledPublishJob::QUEUED, 'available_at' => now()->addSeconds($delay),
                'lease_id' => null, 'leased_until' => null, 'last_error' => $result['error'],
            ]);
            $post->update(['state' => 'QUEUE', 'last_error' => $result['error']]);

            return 'retry';
        }, attempts: 3);
    }

    private function fail(Post $post, ScheduledPublishJob $job, string $error): void
    {
        $post->update(['state' => 'ERROR', 'last_error' => $error]);
        $job->update([
            'status' => ScheduledPublishJob::FAILED, 'lease_id' => null, 'leased_until' => null, 'last_error' => $error,
        ]);
        $this->failChain($post, $error);
    }

    /**
     * Repeat posts (intervalInDays): NestJS republishes the same row and the
     * calendar expands the occurrences virtually. Here each occurrence is a
     * copy of the root and its comments, queued for the next slot, so every
     * occurrence keeps its own record_key, provider write marker and receipt
     * (a retry of one occurrence can never be mistaken for another) and the
     * calendar shows the next occurrence as a real scheduled post.
     */
    private function repeat(Post $root): void
    {
        if (! $root->interval_in_days) {
            return;
        }
        $date = $this->reanchor($root->publish_date->copy()->addDays($root->interval_in_days), $root->interval_in_days);
        $parent = null;
        foreach ([$root, ...$root->comments()] as $source) {
            $copy = $source->replicate([
                'group_key', 'state', 'publish_date', 'published_at', 'publish_started_at', 'provider_write_started_at',
                'record_key', 'release_id', 'release_url', 'last_error', 'provider_upload_session', 'parent_post_id',
            ]);
            $copy->fill([
                'group_key' => (string) Str::uuid(), 'state' => 'QUEUE', 'publish_date' => $date, 'parent_post_id' => $parent?->id,
            ])->save();
            $copy->attachments()->sync($source->attachments()->get()->mapWithKeys(fn ($media) => [
                $media->id => ['position' => $media->pivot->position, 'alt' => $media->pivot->alt],
            ])->all());
            if ($parent === null) {
                $this->enqueue($copy, $date);
            }
            $parent = $copy;
        }
    }

    /** NestJS reanchorInterval: a date more than the grace late rolls forward on its interval grid. */
    private function reanchor(Carbon $date, int $days): Carbon
    {
        $late = now()->getTimestamp() - $date->getTimestamp();
        if ($late <= self::REANCHOR_GRACE_SECONDS) {
            return $date;
        }
        $interval = $days * 86400;

        return $date->copy()->addSeconds((int) ceil($late / $interval) * $interval);
    }

    /** True when the provider's task queue already runs its maxConcurrentJob publications. */
    private function saturated(string $provider): bool
    {
        $queue = explode('-', $provider)[0];

        return ScheduledPublishJob::query()->where('status', ScheduledPublishJob::RUNNING)->where('leased_until', '>', now())
            ->whereHas('post.connection', fn (Builder $connection) => $connection
                ->where(fn (Builder $provider) => $provider->where('provider', $queue)->orWhere('provider', 'like', $queue.'-%')))
            ->count() >= (self::CONCURRENCY[$queue] ?? 1);
    }
}

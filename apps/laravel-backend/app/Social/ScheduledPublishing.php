<?php

namespace App\Social;

use App\Models\Post;
use App\Models\ScheduledPublishJob;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ScheduledPublishing
{
    private const MAX_ATTEMPTS = 5;
    private const LEASE_SECONDS = 180;
    private const BACKOFF = [60, 300, 900, 1800];

    public function __construct(private PostPublication $publication) {}

    // Call while holding the post row lock.
    public function enqueue(Post $post, DateTimeInterface $date): void
    {
        ScheduledPublishJob::query()->updateOrCreate(['post_id' => $post->id], [
            'status' => ScheduledPublishJob::QUEUED, 'available_at' => $date,
            'attempts' => 0, 'lease_id' => null, 'leased_until' => null, 'last_error' => null,
        ]);
    }

    public function run(string $postId): string
    {
        $claim = DB::transaction(function () use ($postId): ?array {
            $post = Post::query()->lockForUpdate()->find($postId);
            $job = $post ? ScheduledPublishJob::query()->due()->lockForUpdate()->find($postId) : null;
            if (! $job || ! in_array($post->state, ['QUEUE', 'PUBLISHING'], true)) {
                return null;
            }

            if ($job->attempts >= self::MAX_ATTEMPTS) {
                $this->fail($post, $job, 'A worker stopped during the last attempt. Check the post before retrying.');

                return ['outcome' => 'failed', 'attempts' => $job->attempts];
            }

            $channel = $post->connection;
            if (! $channel->disabled && $channel->publish_blocked_until?->isFuture()) {
                $job->update([
                    'status' => ScheduledPublishJob::QUEUED, 'available_at' => $channel->publish_blocked_until,
                    'lease_id' => null, 'leased_until' => null,
                ]);
                $post->update(['state' => 'QUEUE']);

                return ['outcome' => 'deferred', 'attempts' => $job->attempts];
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

                return 'published';
            }

            if (! $result['retryable'] || $job->attempts >= self::MAX_ATTEMPTS) {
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
    }
}

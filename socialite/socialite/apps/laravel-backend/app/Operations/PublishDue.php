<?php

namespace App\Operations;

use App\Models\ScheduledPublishJob;
use App\Social\ScheduledPublishing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PublishDue
{
    public function __construct(private ScheduledPublishing $publishing) {}

    /** Publishes a bounded batch of due posts. Returns false when another run holds the lock. */
    public function run(int $limit, int $seconds, callable $line): bool
    {
        $lock = Cache::lock('postiz-publish-due', 240);
        if (! $lock->get()) {
            return false;
        }
        try {
            $activity = DB::table('publish_scheduler_activity')->where('id', 1);
            $activity->update(['last_started_at' => now()]);
            $deadline = hrtime(true) + $seconds * 1_000_000_000;
            $done = [];
            // Batches until the limit, the time budget or the due jobs run out.
            while (count($done) < $limit && hrtime(true) < $deadline) {
                $jobs = ScheduledPublishJob::query()->due()->whereNotIn('post_id', array_keys($done) ?: [''])
                    ->orderBy('available_at')->orderBy('post_id')->limit(min(10, $limit - count($done)))->pluck('post_id');
                if ($jobs->isEmpty()) {
                    break;
                }
                foreach ($jobs as $postId) {
                    if (hrtime(true) >= $deadline) {
                        break;
                    }
                    $done[$postId] = true;
                    $line($postId.' '.$this->publishing->run($postId));
                }
            }
            $activity->update(['last_finished_at' => now()]);
        } finally {
            $lock->release();
        }

        return true;
    }
}

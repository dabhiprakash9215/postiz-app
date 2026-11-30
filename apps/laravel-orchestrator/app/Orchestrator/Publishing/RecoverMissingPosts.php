<?php

namespace App\Orchestrator\Publishing;

use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Social\ScheduledPublishing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * missingPostWorkflow / searchForMissingThreeHoursPosts: scheduled root posts
 * of the last two days whose publish time passed without a live publishing
 * job are queued again. A post that ever started a publication attempt
 * (record_key) is never touched: it may already be live.
 */
class RecoverMissingPosts
{
    public function __construct(private ScheduledPublishing $publishing) {}

    /** @return list<string> the ids of the queued posts */
    public function run(int $limit = 500): array
    {
        $ids = $this->missing()->orderBy('publish_date')->limit($limit)->pluck('id');
        $queued = [];
        foreach ($ids as $id) {
            // The list can be long; each post is checked again under its lock.
            $recovered = DB::transaction(function () use ($id): bool {
                $post = $this->missing()->lockForUpdate()->find($id);
                if (! $post) {
                    return false;
                }
                $this->publishing->enqueue($post, now());

                return true;
            }, attempts: 3);
            if ($recovered) {
                $queued[] = $id;
            }
        }

        return $queued;
    }

    private function missing(): Builder
    {
        return Post::query()->where('state', 'QUEUE')->whereNull('parent_post_id')->whereNull('record_key')
            ->where('publish_date', '>=', now()->subDays(2))->where('publish_date', '<', now())
            ->whereHas('connection', fn (Builder $connection) => $connection
                ->where('disabled', false)->where('refresh_needed', false)->where('in_between_steps', false))
            ->whereNotExists(fn ($job) => $job->from('scheduled_publish_jobs')->whereColumn('scheduled_publish_jobs.post_id', 'posts.id')
                ->whereIn('status', [ScheduledPublishJob::QUEUED, ScheduledPublishJob::RUNNING]));
    }
}

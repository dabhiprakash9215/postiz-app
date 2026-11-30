<?php

namespace App\Operations;

use App\Models\ScheduledPublishJob;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PublishDiagnostics
{
    public function interruptedCount(int $minutes): int
    {
        return $this->interrupted(
            DB::table('posts')->leftJoin('scheduled_publish_jobs', 'posts.id', '=', 'scheduled_publish_jobs.post_id'),
            now()->subMinutes($minutes),
        )->count();
    }

    public function inspect(int $minutes, int $limit, ?string $postId): array
    {
        $now = now();
        $query = DB::table('posts')
            ->join('social_connections', 'posts.social_connection_id', '=', 'social_connections.id')
            ->leftJoin('scheduled_publish_jobs', 'posts.id', '=', 'scheduled_publish_jobs.post_id')
            ->select([
                'posts.id as postId', 'posts.organization_id as organizationId',
                'social_connections.provider', 'social_connections.disabled as channelDisabled',
                'posts.state as postState', 'posts.publish_date as scheduledFor',
                'posts.publish_started_at as attemptStartedAt', 'posts.provider_write_started_at as providerWriteStartedAt',
                'posts.published_at as publishedAt', 'scheduled_publish_jobs.status as jobState',
                'scheduled_publish_jobs.attempts', 'scheduled_publish_jobs.available_at as nextAttemptAt',
                'scheduled_publish_jobs.leased_until as leaseUntil',
            ])
            ->selectRaw("(COALESCE(posts.release_id, '') <> '' OR COALESCE(posts.release_url, '') <> '') AS hasReceipt");

        if ($postId !== null) {
            return $query->where('posts.id', $postId)->get()->all();
        }

        return $query->where(function (Builder $issues) use ($now, $minutes): void {
            $issues->where('scheduled_publish_jobs.status', ScheduledPublishJob::FAILED)
                ->orWhere(function (Builder $expired) use ($now): void {
                    $expired->where('scheduled_publish_jobs.status', ScheduledPublishJob::RUNNING)
                        ->where('scheduled_publish_jobs.leased_until', '<=', $now);
                })->orWhere(function (Builder $immediateError): void {
                    $immediateError->whereNull('scheduled_publish_jobs.post_id')
                        ->where('posts.state', 'ERROR')->whereNotNull('posts.publish_started_at');
                })->orWhere(fn (Builder $interrupted) => $this->interrupted($interrupted, $now->copy()->subMinutes($minutes)));
        })->orderByDesc('posts.updated_at')->orderBy('posts.id')->limit($limit)->get()->all();
    }

    private function interrupted(Builder $query, Carbon $cutoff): Builder
    {
        return $query->whereNull('scheduled_publish_jobs.post_id')->where('posts.state', 'PUBLISHING')
            ->where('posts.publish_started_at', '<=', $cutoff);
    }
}

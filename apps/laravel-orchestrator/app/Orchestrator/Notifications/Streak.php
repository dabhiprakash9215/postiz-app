<?php

namespace App\Orchestrator\Notifications;

use App\Models\EmailOutbox;
use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Orchestration\Mailer;
use App\Orchestration\Notifications;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * streakWorkflowV2: one run per organization that posts do not restart. It
 * wakes up when the last publish is a day old and ends the streak only if
 * nothing newer was published meanwhile.
 */
class Streak extends Workflow
{
    public const TYPE = 'streak';

    private const DAY = 86400;

    public function handle(OrchestratorJob $job): Step
    {
        $organizationId = $job->payload['organization_id'];
        $lastPost = $job->state['last_post'] ?? null;
        if ($lastPost === null) {
            // Started by a publish.
            Organization::query()->whereKey($organizationId)->whereNull('streak_since')->update(['streak_since' => now()]);

            return Step::next(['last_post' => now()->getTimestamp()], now()->addSeconds(self::DAY));
        }

        $lastPost = max((int) $lastPost, $this->lastPublishDate($organizationId) ?? 0);
        if ($lastPost + self::DAY > now()->getTimestamp()) {
            return Step::next(['last_post' => $lastPost], Carbon::createFromTimestamp($lastPost + self::DAY));
        }

        DB::transaction(function () use ($organizationId): void {
            foreach (Notifications::members($organizationId) as $user) {
                if ($user->send_streak_emails) {
                    Mailer::send($user->email, 'Streak Ended', "<p>Your streak has ended! You didn't post anything in the last 24 hours. Schedule a post now to start a new streak!</p>", EmailOutbox::BOTTOM);
                }
            }
            Organization::query()->whereKey($organizationId)->update(['streak_since' => null]);
        });

        return Step::complete();
    }

    /** Unix time of the latest publish, counting posts about to publish, never in the future. */
    private function lastPublishDate(string $organizationId): ?int
    {
        // A post scheduled exactly a day after the previous one must not end the streak.
        $lookahead = now()->addMinutes(5);
        // Roots only, like NestJS (parentPostId: null): comments follow their root.
        $latest = Post::query()->where('organization_id', $organizationId)->whereNull('parent_post_id')
            ->where(fn ($posts) => $posts->whereIn('state', ['PUBLISHED', Post::INBOX_DELIVERED, 'PUBLISHING'])
                ->orWhere(fn ($queued) => $queued->where('state', 'QUEUE')->where('publish_date', '<=', $lookahead)))
            ->max('publish_date');

        return $latest ? min(Carbon::parse($latest)->getTimestamp(), now()->getTimestamp()) : null;
    }
}

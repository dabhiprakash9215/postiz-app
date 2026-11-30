<?php

namespace App\Orchestrator\Notifications;

use App\Models\EmailOutbox;
use App\Models\GoogleWorkspaceAccount;
use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Models\User;
use App\Orchestration\Mailer;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use Illuminate\Support\Str;

/**
 * Emails the author of a scheduled post that it is about to publish, if the
 * author connected a Google Calendar. Runs at the reminder time queued by
 * StartPublishReminder; a post that was rescheduled, unscheduled or deleted
 * since, or whose author disconnected or turned off their calendar, is skipped.
 */
class PublishReminder extends Workflow
{
    public const TYPE = 'notifications.publish-reminder';

    /** Whether the post's author has an active, connected Google Calendar. */
    public static function hasCalendar(Post $post): bool
    {
        return $post->created_by_user_id !== null && GoogleWorkspaceAccount::query()->active()
            ->where('organization_id', $post->organization_id)->where('user_id', $post->created_by_user_id)
            ->where('calendar_enabled', true)->exists();
    }

    public function handle(OrchestratorJob $job): Step
    {
        $post = Post::query()->with('connection')->where('organization_id', $job->organization_id)
            ->find($job->payload['post_id'] ?? null);
        if (! $post || ! $post->connection || $post->state !== 'QUEUE'
            || $post->publish_date->getTimestamp() !== (int) ($job->payload['publish_at'] ?? 0)
            || ! $post->publish_date->isFuture() || ! self::hasCalendar($post)) {
            return Step::complete();
        }

        $minutes = max(1, (int) ceil(now()->diffInSeconds($post->publish_date) / 60));
        $provider = ucfirst($post->connection->provider);
        $preview = Str::limit(trim((string) $post->content), 120);
        $subject = "Your $provider post will be published in $minutes minutes";
        $message = "Reminder: your $provider post for {$post->connection->handle} will be published in $minutes minutes"
            .' (at '.$post->publish_date->copy()->utc()->format('Y-m-d H:i').' UTC)'
            .($preview !== '' ? ": $preview" : '.');

        // Private to the author: one email, no in-app notification (those are
        // shown to every member). hasCalendar() already checked the membership.
        $author = User::query()->find($post->created_by_user_id);
        if ($author) {
            Mailer::send($author->email, $subject, e($message), EmailOutbox::TOP);
        }

        return Step::complete();
    }
}

<?php

namespace App\Orchestrator\Notifications;

use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Services\GoogleWorkspaceService;

/**
 * post.changed: queues the reminder of a scheduled post for the configured
 * minutes before it publishes. The key holds the publish date, so saving the
 * same schedule twice reminds once, and a rescheduled post gets a new
 * reminder while the old one finds the date changed and stops.
 */
class StartPublishReminder extends Workflow
{
    public const TYPE = GoogleWorkspaceService::REMINDER_WORKFLOW;

    public function handle(OrchestratorJob $job): Step
    {
        $post = Post::query()->where('organization_id', $job->organization_id)->find($job->payload['post_id'] ?? null);
        if (! $post || $post->parent_post_id !== null || $post->state !== 'QUEUE' || ! $post->publish_date->isFuture()) {
            return Step::complete();
        }
        // Reminders are part of the Google Calendar integration: only an author
        // with a connected calendar is reminded, about their own posts.
        if (! PublishReminder::hasCalendar($post)) {
            return Step::complete();
        }

        $remindAt = $post->publish_date->copy()->subMinutes(max(1, (int) config('postiz.publish_reminder_minutes', 15)));
        $publishAt = $post->publish_date->getTimestamp();
        Workflows::startOnce(PublishReminder::TYPE, [
            'post_id' => $post->id, 'organization_id' => $post->organization_id, 'publish_at' => $publishAt,
        ], PublishReminder::TYPE.':'.$post->id.':'.$publishAt, $remindAt->isFuture() ? $remindAt : null, $post->organization_id);

        return Step::complete();
    }
}

<?php

namespace App\Orchestrator\Notifications;

use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Orchestration\Notifications;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use Illuminate\Support\Str;

/** post.failed: emails the members who want failure emails right away. */
class PostFailedNotification extends Workflow
{
    public const TYPE = 'notifications.post-failed';

    public function handle(OrchestratorJob $job): Step
    {
        $post = Post::query()->with('connection')->find($job->payload['post_id'] ?? null);
        if (! $post || ! $post->connection) {
            return Step::complete();
        }
        // A failed comment leaves its root published; the comment holds the error.
        $failedId = $job->payload['failed_post_id'] ?? $post->id;
        $failed = $failedId === $post->id ? $post : Post::query()->where('organization_id', $post->organization_id)->find($failedId);
        if ($failed?->state !== 'ERROR') {
            return Step::complete();
        }

        $provider = $post->connection->provider;
        $name = $post->connection->handle;
        $error = Str::limit(trim((string) $failed->last_error), 500);
        $what = $failed->id === $post->id ? '' : ' comments';
        [$subject, $message, $type] = match (true) {
            // The texts the NestJS post workflow sends for each failure kind.
            $error === 'Refresh channel needed' => [
                "We couldn't post to $provider for $name",
                "We couldn't post to $provider for $name because you need to reconnect it. Please enable it and try again.",
                Notifications::INFO,
            ],
            $error === 'Channel disabled' => [
                "We couldn't post to $provider for $name",
                "We couldn't post to $provider for $name because it's disabled. Please enable it and try again.",
                Notifications::INFO,
            ],
            self::unconfirmed($error) => [
                "We couldn't confirm your post on ".ucfirst($provider),
                'Your post was sent to '.ucfirst($provider).", but we couldn't confirm it was published. Please check your $name account before posting again to avoid duplicates.",
                Notifications::FAIL,
            ],
            default => [
                "Error posting$what on $provider for $name",
                "An error occurred while posting$what on $provider".($error !== '' ? ": $error" : ''),
                Notifications::FAIL,
            ],
        };
        Notifications::inApp($post->organization_id, $subject, $message, sendEmail: true, digest: false, type: $type);

        return Step::complete();
    }

    /** The provider may have accepted the post: the publisher stopped instead of retrying. */
    private static function unconfirmed(string $error): bool
    {
        return preg_match('/did not confirm|could not confirm|before (?:sending|posting) it again/i', $error) === 1;
    }
}

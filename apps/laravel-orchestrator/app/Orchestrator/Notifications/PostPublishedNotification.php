<?php

namespace App\Orchestrator\Notifications;

use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Orchestration\Notifications;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;

/** post.published: tells the organization, by email through the digest. */
class PostPublishedNotification extends Workflow
{
    public const TYPE = 'notifications.post-published';

    public function handle(OrchestratorJob $job): Step
    {
        $post = Post::query()->with('connection')->find($job->payload['post_id'] ?? null);
        if (! $post || ! $post->connection || ! $post->publicationComplete()) {
            return Step::complete();
        }

        $provider = ucfirst($post->connection->provider);
        Notifications::inApp(
            $post->organization_id,
            "Your post has been published on $provider",
            "Your post has been published on $provider at ".($post->release_url ?? ''),
            sendEmail: true,
            digest: true,
        );

        return Step::complete();
    }
}

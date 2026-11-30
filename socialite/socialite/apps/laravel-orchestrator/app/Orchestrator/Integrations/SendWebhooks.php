<?php

namespace App\Orchestrator\Integrations;

use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Models\Webhook;
use App\Orchestration\SafeUrl;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * post.published: posts the published post to the organization's webhooks
 * (sendWebhooks activity). Best-effort: a failing webhook is logged and
 * skipped. Each webhook is its own step, so a reclaimed job resends at most
 * the webhook in flight.
 */
class SendWebhooks extends Workflow
{
    public const TYPE = 'integrations.send-webhooks';

    public function __construct(private SafeUrl $safeUrl) {}

    public function handle(OrchestratorJob $job): Step
    {
        $post = Post::query()->with('connection')->where('organization_id', $job->organization_id)
            ->find($job->payload['post_id'] ?? null);
        if (! $post || ! $post->connection || ! $post->publicationComplete()) {
            return Step::complete();
        }

        $pending = $job->state['pending'] ?? null;
        if ($pending === null) {
            $pending = Webhook::query()->where('organization_id', $post->organization_id)
                ->forChannel($post->social_connection_id)->orderBy('created_at')->pluck('id')->all();

            return $pending === [] ? Step::complete() : Step::next(['pending' => $pending]);
        }

        $id = array_shift($pending);
        $webhook = Webhook::query()->where('organization_id', $post->organization_id)->find($id);
        if ($webhook) {
            $this->deliver($webhook, $post);
        }

        return $pending === [] ? Step::complete() : Step::next(['pending' => $pending]);
    }

    private function deliver(Webhook $webhook, Post $post): void
    {
        // The URL can hold a secret (chat webhooks), so only the id is logged.
        $target = $this->safeUrl->resolve($webhook->url);
        if ($target === null) {
            Log::warning('Webhook URL is not a public address, skipped', ['webhook_id' => $webhook->id]);

            return;
        }

        try {
            $response = $this->safeUrl->client($target)->asJson()->post($target['url'], [$this->body($post)]);
            if (! $response->successful()) {
                Log::info('Webhook did not accept the post', ['webhook_id' => $webhook->id, 'status' => $response->status()]);
            }
        } catch (Throwable $exception) {
            Log::info('Webhook could not be reached', ['webhook_id' => $webhook->id, 'error' => $exception::class]);
        }
    }

    /** One entry of getPostByForWebhookId, in the Temporal field names. */
    private function body(Post $post): array
    {
        return [
            'id' => $post->id, 'content' => $post->content,
            'publishDate' => $post->publish_date->toISOString(), 'releaseURL' => $post->release_url,
            'state' => $post->state,
            'integration' => [
                'id' => $post->social_connection_id, 'name' => $post->connection->handle,
                'providerIdentifier' => $post->connection->provider, 'picture' => '/no-picture.jpg', 'type' => 'social',
            ],
        ];
    }
}

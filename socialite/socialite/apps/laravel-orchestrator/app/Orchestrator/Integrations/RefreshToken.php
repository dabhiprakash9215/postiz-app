<?php

namespace App\Orchestrator\Integrations;

use App\Models\OrchestratorJob;
use App\Models\SocialConnection;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Social\DirectChannels;
use App\Social\PostPublication;
use App\Social\PublishException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Renews one channel's session (refreshToken activity). A refused credential
 * disconnects the channel; anything else is left for the next sweep.
 */
class RefreshToken extends Workflow
{
    public const TYPE = 'integrations.refresh-token';

    public function __construct(private DirectChannels $channels, private PostPublication $publication) {}

    public function handle(OrchestratorJob $job): Step
    {
        $channel = SocialConnection::query()->where('organization_id', $job->organization_id)
            ->find($job->payload['social_connection_id'] ?? null);
        $adapter = $channel ? $this->channels->find($channel->provider) : null;
        if (! $channel || ! $channel->canPublish() || $channel->refresh_needed || $channel->in_between_steps || ! $adapter?->needsProactiveRefresh()) {
            return Step::complete();
        }

        try {
            $adapter->refreshCredentials($channel, (int) config('integrations.refresh_lead_seconds'));
        } catch (PublishException $exception) {
            if ($exception->retryable) {
                Log::warning('Token refresh failed, retrying on the next sweep', ['social_connection_id' => $channel->id, 'provider' => $channel->provider, 'error' => $exception->getMessage()]);
            } elseif (SocialConnection::query()->find($channel->id)?->canPublish()) {
                // A refused credential, not a disabled channel: the same flag and
                // event as a refused publish (refreshNeeded).
                $this->publication->disconnect($channel, $exception->getMessage());
                Log::warning('Token refresh was refused, the channel needs reconnecting', ['social_connection_id' => $channel->id, 'provider' => $channel->provider]);
            }
        } catch (Throwable $exception) {
            // Transport errors can quote a request URL that carries a token.
            Log::warning('Token refresh failed, retrying on the next sweep', ['social_connection_id' => $channel->id, 'provider' => $channel->provider, 'error' => $exception::class]);
        }

        return Step::complete();
    }
}

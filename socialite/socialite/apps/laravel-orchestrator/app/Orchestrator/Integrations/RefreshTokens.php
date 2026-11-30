<?php

namespace App\Orchestrator\Integrations;

use App\Models\OrchestratorJob;
use App\Models\SocialConnection;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Social\DirectChannels;

/**
 * Replaces the per-channel refreshTokenWorkflow sleeps: every 15 minutes it
 * starts one refresh job per channel whose long-lived token expires soon.
 */
class RefreshTokens extends Workflow
{
    public const TYPE = 'integrations.refresh-tokens';

    public function __construct(private DirectChannels $channels) {}

    public function handle(OrchestratorJob $job): Step
    {
        $providers = array_values(array_filter(DirectChannels::identifiers(), fn (string $provider) => $this->channels->find($provider)?->needsProactiveRefresh()));
        if ($providers === []) {
            return Step::complete();
        }

        SocialConnection::query()->connected()->where('disabled', false)->where('refresh_needed', false)->where('in_between_steps', false)->whereIn('provider', $providers)
            ->whereNotNull('access_expires_at')->where('access_expires_at', '<=', now()->addSeconds((int) config('integrations.refresh_lead_seconds')))
            ->orderBy('access_expires_at')->limit(max(1, (int) config('integrations.refresh_batch')))
            ->get(['id', 'organization_id'])
            ->each(fn (SocialConnection $channel) => Workflows::start(RefreshToken::TYPE, [
                'social_connection_id' => $channel->id, 'organization_id' => $channel->organization_id,
            ], RefreshToken::TYPE.':'.$channel->id));

        return Step::complete();
    }
}

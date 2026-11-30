<?php

namespace App\Orchestrator\Notifications;

use App\Models\OrchestratorJob;
use App\Models\SocialConnection;
use App\Orchestration\Notifications;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use Illuminate\Support\Str;

/** channel.disconnected: asks every member to reconnect the channel. */
class ChannelDisconnectedNotification extends Workflow
{
    public const TYPE = 'notifications.channel-disconnected';

    public function handle(OrchestratorJob $job): Step
    {
        $connection = SocialConnection::query()->find($job->payload['social_connection_id'] ?? null);
        if (! $connection) {
            return Step::complete();
        }

        $reason = Str::limit(trim((string) ($job->payload['reason'] ?? '')), 500);
        $launches = rtrim((string) config('postiz.frontend_url'), '/').'/launches';
        Notifications::inApp(
            $connection->organization_id,
            "Could not refresh your {$connection->provider} channel",
            trim("Could not refresh your {$connection->provider} channel $reason").". Please go back to the system and connect it again $launches",
            sendEmail: true,
            digest: false,
            type: Notifications::INFO,
        );

        return Step::complete();
    }
}

<?php

namespace App\Orchestrator\Notifications;

use App\Models\OrchestratorJob;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;

/** post.published: starts the organization's streak, or keeps the running one. */
class StartStreak extends Workflow
{
    public const TYPE = 'notifications.streak-start';

    public function handle(OrchestratorJob $job): Step
    {
        $organizationId = $job->payload['organization_id'] ?? null;
        if ($organizationId) {
            Workflows::start(Streak::TYPE, ['organization_id' => $organizationId], Streak::TYPE.':'.$organizationId);
        }

        return Step::complete();
    }
}

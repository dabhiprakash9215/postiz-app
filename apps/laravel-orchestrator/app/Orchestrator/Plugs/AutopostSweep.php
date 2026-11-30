<?php

namespace App\Orchestrator\Plugs;

use App\Models\AutoPost;
use App\Models\OrchestratorJob;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;

/**
 * Replaces the hourly loop of each NestJS autoPostWorkflow: starts one run per
 * active autopost. A run that is still live is kept.
 */
class AutopostSweep extends Workflow
{
    public const TYPE = 'plugs.autopost-sweep';

    public function handle(OrchestratorJob $job): Step
    {
        AutoPost::query()->where('active', true)->select(['id', 'organization_id'])
            ->chunkById(200, function ($autoposts): void {
                foreach ($autoposts as $autopost) {
                    Workflows::start(RunAutopost::TYPE, ['autopost_id' => $autopost->id, 'organization_id' => $autopost->organization_id],
                        RunAutopost::TYPE.':'.$autopost->id, null, $autopost->organization_id);
                }
            });

        return Step::complete();
    }
}

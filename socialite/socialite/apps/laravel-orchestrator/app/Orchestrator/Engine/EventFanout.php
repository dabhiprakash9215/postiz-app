<?php

namespace App\Orchestrator\Engine;

use App\Models\OrchestratorJob;
use App\Orchestration\Workflows;
use Illuminate\Support\Facades\DB;

/**
 * Turns one recorded domain event into one job per subscribed workflow, in a
 * single transaction, so every subscriber runs and retries on its own.
 */
class EventFanout extends Workflow
{
    public function __construct(private Registry $registry) {}

    public function handle(OrchestratorJob $job): Step
    {
        $event = substr($job->type, strlen(Workflows::EVENT_PREFIX));
        DB::transaction(function () use ($job, $event): void {
            foreach ($this->registry->subscribers($event) as $type) {
                // The event id makes a reclaimed fan-out start each subscriber once.
                Workflows::startOnce($type, $job->payload, $type.':'.$job->id, null, $job->organization_id);
            }
        }, attempts: 3);

        return Step::complete();
    }

    public function maxAttempts(): int
    {
        return 10;
    }
}

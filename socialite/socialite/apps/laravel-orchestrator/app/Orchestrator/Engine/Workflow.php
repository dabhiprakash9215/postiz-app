<?php

namespace App\Orchestrator\Engine;

use App\Models\OrchestratorJob;

/**
 * A durable workflow handled by the cron runner. handle() runs one step and
 * must stay well inside the lease and the cron time budget: long waits are
 * Step::next() with a later time, never a sleep in PHP.
 *
 * A step can run again after a crash (the lease expires and the job is
 * reclaimed), so a step that performs an irreversible provider call has to
 * record a marker before the call and check it on entry, like the publishing
 * adapters do with provider_write_started_at.
 */
abstract class Workflow
{
    abstract public function handle(OrchestratorJob $job): Step;

    /** Attempts of one step before the job fails. */
    public function maxAttempts(): int
    {
        return 3;
    }

    /** How long a claimed step may run before another worker may reclaim it. */
    public function leaseSeconds(): int
    {
        return 300;
    }

    /** Delay before retrying a failed step, by attempt number (1-based). */
    public function retryDelay(int $attempt): int
    {
        return [120, 120, 120][$attempt - 1] ?? 120;
    }

    /** Called once when the job fails for good. Must not throw. */
    public function failed(OrchestratorJob $job, string $error): void {}
}

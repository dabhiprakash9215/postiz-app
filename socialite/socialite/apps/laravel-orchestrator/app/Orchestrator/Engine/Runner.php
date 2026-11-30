<?php

namespace App\Orchestrator\Engine;

use App\Models\OrchestratorJob;
use App\Orchestration\Redact;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Claims due jobs with a compare-and-set lease, runs one step of each outside
 * any transaction, and settles the result only while the lease still belongs
 * to this run. An expired lease (a worker that died) is reclaimed by a later
 * run and counts as an attempt.
 */
class Runner
{
    public function __construct(private Registry $registry) {}

    /** @return array<int, array{id: string, type: string, outcome: string}>|null null when another run holds the lock */
    public function run(int $limit, int $seconds): ?array
    {
        $lock = Cache::lock('postiz-orchestrator-work', max(60, $seconds + 30));
        if (! $lock->get()) {
            return null;
        }

        $results = [];
        try {
            $activity = DB::table('orchestrator_activity')->where('id', 1);
            $activity->update(['last_started_at' => now()]);
            $deadline = hrtime(true) + $seconds * 1_000_000_000;
            while (count($results) < $limit && hrtime(true) < $deadline) {
                $ids = OrchestratorJob::query()->due()->orderBy('available_at')->orderBy('id')
                    ->limit(min(10, $limit - count($results)))->pluck('id');
                if ($ids->isEmpty()) {
                    break;
                }
                foreach ($ids as $id) {
                    if (hrtime(true) >= $deadline || count($results) >= $limit) {
                        break;
                    }
                    $result = $this->runOne($id);
                    if ($result !== null) {
                        $results[] = $result;
                    }
                }
            }
            $activity->update(['last_finished_at' => now()]);
        } finally {
            $lock->release();
        }

        return $results;
    }

    /** Runs one step of a job if it can be claimed. */
    public function runOne(string $id): ?array
    {
        $job = OrchestratorJob::query()->find($id);
        if (! $job) {
            return null;
        }
        $workflow = $this->registry->resolve($job->type);
        if (! $workflow) {
            // Unknown types stay visible for an operator instead of being dropped.
            OrchestratorJob::query()->whereKey($id)->due()->update([
                'status' => OrchestratorJob::FAILED, 'last_error' => 'No workflow is registered for '.$job->type.'.',
                'lease_id' => null, 'leased_until' => null, 'finished_at' => now(),
            ]);

            return ['id' => $id, 'type' => $job->type, 'outcome' => 'unknown'];
        }

        $lease = (string) Str::uuid();
        $claimed = OrchestratorJob::query()->whereKey($id)->due()->update([
            'status' => OrchestratorJob::RUNNING, 'lease_id' => $lease,
            'leased_until' => now()->addSeconds($workflow->leaseSeconds()),
            'attempts' => DB::raw('attempts + 1'),
        ]);
        if ($claimed !== 1) {
            return null;
        }
        $job->refresh();

        if ($job->attempts > $workflow->maxAttempts()) {
            $this->settle($job, $workflow, Step::fail($job->last_error ?: 'A worker stopped during the last attempt.'));

            return ['id' => $id, 'type' => $job->type, 'outcome' => 'failed'];
        }

        try {
            $step = $workflow->handle($job);
        } catch (Throwable $exception) {
            $error = Redact::message($exception->getMessage()) ?: $exception::class;
            Log::warning('Orchestrator step failed', ['job_id' => $id, 'type' => $job->type, 'attempt' => $job->attempts, 'error' => $error]);
            $step = Step::retry($error);
        }

        return ['id' => $id, 'type' => $job->type, 'outcome' => $this->settle($job, $workflow, $step)];
    }

    private function settle(OrchestratorJob $job, Workflow $workflow, Step $step): string
    {
        $owned = OrchestratorJob::query()->whereKey($job->id)->where('status', OrchestratorJob::RUNNING)->where('lease_id', $job->lease_id);
        $released = ['lease_id' => null, 'leased_until' => null];

        if ($step->kind === Step::RETRY && $job->attempts >= $workflow->maxAttempts()) {
            $step = Step::fail($step->error ?? 'The step failed.');
        }

        $outcome = match ($step->kind) {
            Step::COMPLETE => $owned->update($released + ['status' => OrchestratorJob::COMPLETED, 'last_error' => null, 'finished_at' => now()]) ? 'completed' : 'lost',
            // A null state keeps the stored progress.
            Step::NEXT => $owned->update($released + ($step->state === null ? [] : ['state' => json_encode($step->state, JSON_THROW_ON_ERROR)]) + [
                'status' => OrchestratorJob::QUEUED,
                'available_at' => is_int($step->at) ? now()->addSeconds(max(0, $step->at)) : $step->at,
                'attempts' => 0, 'last_error' => null,
            ]) ? 'next' : 'lost',
            Step::RETRY => $owned->update($released + [
                'status' => OrchestratorJob::QUEUED, 'last_error' => $step->error,
                'available_at' => now()->addSeconds(is_int($step->at) ? max(0, $step->at) : $workflow->retryDelay($job->attempts)),
            ]) ? 'retry' : 'lost',
            default => $owned->update($released + ['status' => OrchestratorJob::FAILED, 'last_error' => $step->error, 'finished_at' => now()]) ? 'failed' : 'lost',
        };

        if ($outcome === 'failed') {
            try {
                $workflow->failed($job->refresh(), (string) $step->error);
            } catch (Throwable $exception) {
                Log::error('Orchestrator failure handler threw', ['job_id' => $job->id, 'type' => $job->type, 'error' => $exception->getMessage()]);
            }
        }
        if ($outcome !== 'next') {
            Log::info('Orchestrator step finished', ['job_id' => $job->id, 'type' => $job->type, 'attempt' => $job->attempts, 'outcome' => $outcome]);
        }

        return $outcome;
    }
}

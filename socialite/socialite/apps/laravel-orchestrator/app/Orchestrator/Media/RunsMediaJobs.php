<?php

namespace App\Orchestrator\Media;

use App\Models\OrchestratorJob;
use App\Orchestration\Redact;
use App\Orchestrator\Engine\Step;
use App\Services\Media\Clipping\ClippingStop;
use Closure;
use Throwable;

/**
 * runJob of the clipping workflows: runs one media service job to its end,
 * one step per submit or poll. Only a "retry" answer submits it again (three
 * times at most); a job that never answered within its hour is failed, its
 * twin could still be sitting in the queue. The job id lives in the state
 * under "run" and is dropped when the answer is handed to $then.
 */
trait RunsMediaJobs
{
    private const FAST_POLLS = 12;
    private const FAST_SECONDS = 5;
    private const SLOW_SECONDS = 15;
    private const JOB_SECONDS = 3600;
    private const MAX_SUBMITS = 3;

    /**
     * @param  Closure(): string  $submit
     * @param  Closure(string): array{state: string}  $check
     * @param  Closure(array): Step  $then  receives the answer, or ['state' => 'failed']
     */
    private function runJob(OrchestratorJob $job, array $state, Closure $submit, Closure $check, Closure $then): Step
    {
        $run = $state['run'] ?? ['submits' => 0];
        if (! isset($run['job'])) {
            if ($run['submits'] >= self::MAX_SUBMITS) {
                return $then(['state' => 'failed']);
            }

            // A plain POST: a repeat after the queue accepted the job only costs
            // the second job, which writes the same files; three attempts at most
            try {
                $id = $submit();
            } catch (ClippingStop $stop) {
                throw $stop;
            } catch (Throwable $exception) {
                return $job->attempts >= 3 ? Step::fail($this->redact($exception->getMessage())) : Step::retry($this->redact($exception->getMessage()), 10 * 2 ** ($job->attempts - 1));
            }

            return Step::next(['run' => ['job' => $id, 'submits' => $run['submits'] + 1, 'polls' => 0, 'until' => now()->getTimestamp() + self::JOB_SECONDS]] + $state, self::FAST_SECONDS);
        }

        if (now()->getTimestamp() > $run['until']) {
            return $then(['state' => 'failed']);
        }
        $answer = $check($run['job']);

        return match ($answer['state']) {
            // most jobs answer within a minute; one on a cold endpoint is polled slower
            'pending' => Step::next(['run' => ['polls' => $run['polls'] + 1] + $run] + $state, $run['polls'] + 1 < self::FAST_POLLS ? self::FAST_SECONDS : self::SLOW_SECONDS),
            'retry' => Step::next(['run' => ['submits' => $run['submits']]] + $state, 0),
            default => $then($answer),
        };
    }

    /** Bookkeeping and polls ride out an outage of a few minutes; AI calls are tried three times. */
    private function retryOrFail(OrchestratorJob $job, Throwable $exception, bool $aiCall): Step
    {
        $error = $this->redact($exception->getMessage()) ?: $exception::class;
        if ($job->attempts >= ($aiCall ? 3 : 10)) {
            return Step::fail($error);
        }

        return Step::retry($error, $aiCall ? 60 : min(120, 10 * 2 ** ($job->attempts - 1)));
    }

    // Transport errors quote the request URL, and a presigned URL is as good as a key while it lives
    private function redact(string $message): string
    {
        return Redact::message($message);
    }
}

<?php

namespace App\Orchestrator\Media;

use App\Models\OrchestratorJob;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Services\Media\MediaProcessing;
use Throwable;

/**
 * processMediaWorkflow, started by MEDIA_UPLOADED. The original is staged in
 * the bucket, then the job is submitted exactly once: a plain POST with no
 * idempotency key, so a submit that failed or was interrupted releases the
 * media as failed instead of running twice. The job is then polled on every
 * run for up to an hour (the RunPod job TTL); terminal answers are recorded
 * by the service and any terminal failure of this workflow fails the media.
 */
class ProcessMedia extends Workflow
{
    use RunsMediaJobs;

    public const TYPE = 'media.process';

    private const POLL_SECONDS = 5;
    private const MAX_SECONDS = 3600;

    public function __construct(private MediaProcessing $processing) {}

    public function handle(OrchestratorJob $job): Step
    {
        [$media, $organization] = [(string) ($job->payload['media_id'] ?? ''), (string) $job->organization_id];
        $state = $job->state ?? [];

        try {
            return match ($state['phase'] ?? 'stage') {
                'stage' => $this->processing->stage($media, $organization) ? Step::next(['phase' => 'submit'], 0) : Step::complete(),
                'submit' => $this->submit($job, $media, $organization),
                'poll' => $this->poll($state, $media, $organization),
            };
        } catch (Throwable $exception) {
            return $this->retryOrFail($job, $exception, false);
        }
    }

    public function maxAttempts(): int
    {
        return 10;
    }

    public function failed(OrchestratorJob $job, string $error): void
    {
        $this->processing->fail((string) ($job->payload['media_id'] ?? ''), (string) $job->organization_id, $error);
    }

    private function submit(OrchestratorJob $job, string $media, string $organization): Step
    {
        // a second claim means the last one died during the call, after which
        // the queue may already hold the job
        if ($job->attempts > 1) {
            return Step::fail('Could not submit job');
        }

        try {
            $jobId = $this->processing->submit($media, $organization);
        } catch (Throwable $exception) {
            return Step::fail($this->redact($exception->getMessage()) ?: 'Could not submit job');
        }

        return $jobId === null ? Step::complete()
            : Step::next(['phase' => 'poll', 'job' => $jobId, 'until' => now()->getTimestamp() + self::MAX_SECONDS], self::POLL_SECONDS);
    }

    private function poll(array $state, string $media, string $organization): Step
    {
        if (now()->getTimestamp() > $state['until']) {
            return Step::fail('Processing timed out');
        }

        return $this->processing->check($media, $organization, $state['job']) ? Step::complete() : Step::next(null, self::POLL_SECONDS);
    }
}

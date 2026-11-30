<?php

namespace App\Orchestrator\Media;

use App\Models\OrchestratorJob;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Services\Media\Clipping\ClippingService;
use App\Services\Media\Clipping\ClippingStop;
use Throwable;

/**
 * clippingClipWorkflow: fetch the window of one clip, caption it and render
 * it. A clip that fails is recorded on the clip and never fails anything
 * else; the other clips of the video go on.
 */
class ClippingClip extends Workflow
{
    use RunsMediaJobs;

    public const TYPE = ClippingService::CLIP_WORKFLOW;

    public function __construct(private ClippingService $clipping) {}

    public function handle(OrchestratorJob $job): Step
    {
        $id = (string) ($job->payload['clip_id'] ?? '');
        $state = $job->state ?? [];
        $phase = $state['phase'] ?? 'fetch';

        try {
            return match ($phase) {
                'fetch' => $this->runJob($job, $state, fn () => $this->clipping->submitClipFetch($id), fn (string $jobId) => $this->clipping->checkClipFetch($id, $jobId), function (array $answer) use ($id): Step {
                    if ($answer['state'] !== 'done') {
                        $this->clipping->failClip($id, 'The clip could not be downloaded', true);

                        return Step::complete();
                    }

                    return Step::next(['phase' => 'caption'], 0);
                }),
                'caption' => $this->caption($id),
                'render' => $this->runJob($job, $state, fn () => $this->clipping->submitClipRender($id), fn (string $jobId) => $this->clipping->checkClipRender($id, $jobId), function (array $answer) use ($id): Step {
                    if ($answer['state'] !== 'done') {
                        $this->clipping->failClip($id, 'The clip could not be rendered', true);
                    }

                    return Step::complete();
                }),
            };
        } catch (ClippingStop $stop) {
            $this->clipping->failClip($id, $stop->getMessage(), true);

            return Step::complete();
        } catch (Throwable $exception) {
            return $this->retryOrFail($job, $exception, $phase === 'caption');
        }
    }

    public function maxAttempts(): int
    {
        return 10;
    }

    // captioning can wait on the transcriber for the whole call
    public function leaseSeconds(): int
    {
        return 900;
    }

    // the clip stays pending otherwise, and the finish of the clipping closes it
    public function failed(OrchestratorJob $job, string $error): void
    {
        $this->clipping->failClip((string) ($job->payload['clip_id'] ?? ''), $error);
    }

    private function caption(string $id): Step
    {
        $this->clipping->captionClip($id);

        return Step::next(['phase' => 'render'], 0);
    }
}

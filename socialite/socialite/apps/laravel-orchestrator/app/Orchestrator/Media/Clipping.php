<?php

namespace App\Orchestrator\Media;

use App\Models\ClippingClip as ClipRecord;
use App\Models\OrchestratorJob;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Services\Media\Clipping\ClippingService;
use App\Services\Media\Clipping\ClippingStop;
use Throwable;

/**
 * clippingWorkflow: analyse, transcribe when the video has no captions, pick
 * the clips, run one media.clipping-clip job per clip and wait for them by
 * reading their job rows, then create the drafts and finish. A clip that
 * fails is recorded on the clip and never stops its siblings; a stop written
 * for the customer, or any terminal failure, closes and refunds the clipping.
 * A clipping whose job was cancelled is closed by the media sweep.
 */
class Clipping extends Workflow
{
    use RunsMediaJobs;

    public const TYPE = ClippingService::WORKFLOW;

    // the clips' own jobs are bounded (two one-hour jobs and a caption each);
    // past this the finish fails whatever is still unrendered
    private const WAIT_SECONDS = 3 * 3600;
    private const WAIT_POLL_SECONDS = 30;

    public function __construct(private ClippingService $clipping) {}

    public function handle(OrchestratorJob $job): Step
    {
        $id = (string) ($job->payload['clipping_id'] ?? '');
        $state = $job->state ?? [];
        $phase = $state['phase'] ?? 'analyse';

        try {
            return match ($phase) {
                'analyse' => $this->runJob($job, $state, fn () => $this->clipping->submitAnalyse($id), fn (string $jobId) => $this->clipping->checkAnalyse($id, $jobId), function (array $answer) use ($id): Step {
                    if ($answer['state'] !== 'done') {
                        $this->clipping->failClipping($id, 'The video could not be analysed', true);

                        return Step::complete();
                    }

                    return Step::next(['phase' => empty($answer['transcribe']) ? 'pick' : 'transcribe'], 0);
                }),
                'transcribe' => $this->then(fn () => $this->clipping->transcribe($id), ['phase' => 'pick']),
                'pick' => $this->pick($job, $id),
                'wait' => $this->wait($id, $state),
                // the clips are in the media library by now; a draft that could
                // not be created is reported on the clipping and never takes them away
                'drafts' => $this->then(fn () => $this->clipping->createDrafts($id), ['phase' => 'finish']),
                'finish' => $this->then(fn () => $this->clipping->finishClipping($id), null),
            };
        } catch (ClippingStop $stop) {
            $this->clipping->failClipping($id, $stop->getMessage(), true);

            return Step::complete();
        } catch (Throwable $exception) {
            return $this->retryOrFail($job, $exception, in_array($phase, ['transcribe', 'pick'], true));
        }
    }

    public function maxAttempts(): int
    {
        return 10;
    }

    // transcribing and picking wait on an AI provider for the whole call
    public function leaseSeconds(): int
    {
        return 900;
    }

    public function failed(OrchestratorJob $job, string $error): void
    {
        $this->clipping->failClipping((string) ($job->payload['clipping_id'] ?? ''), $error);
    }

    private function pick(OrchestratorJob $job, string $id): Step
    {
        // One job per clip, so ten clips polling side by side never share one
        // row; the key starts each clip once even when this step runs again
        foreach ($this->clipping->pickClips($id) as $clipId) {
            Workflows::startOnce(ClippingClip::TYPE, ['clip_id' => $clipId, 'organization_id' => $job->organization_id], 'clipping_clip_'.$clipId);
        }

        return Step::next(['phase' => 'wait', 'until' => now()->getTimestamp() + self::WAIT_SECONDS], self::WAIT_POLL_SECONDS);
    }

    // A clip job that died still leaves its clip unrendered, which the finish reads from the records
    private function wait(string $id, array $state): Step
    {
        $keys = ClipRecord::query()->where('clipping_id', $id)->pluck('id')->map(fn (string $clipId) => 'clipping_clip_'.$clipId);
        $running = OrchestratorJob::query()->whereIn('unique_key', $keys)->whereIn('status', OrchestratorJob::LIVE)->exists();

        return $running && now()->getTimestamp() <= $state['until'] ? Step::next(null, self::WAIT_POLL_SECONDS) : Step::next(['phase' => 'drafts'], 0);
    }

    private function then(callable $step, ?array $next): Step
    {
        $step();

        return $next === null ? Step::complete() : Step::next($next, 0);
    }
}

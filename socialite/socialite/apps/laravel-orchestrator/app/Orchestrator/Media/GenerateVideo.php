<?php

namespace App\Orchestrator\Media;

use App\Models\Credit;
use App\Models\Media;
use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Services\Media\Credits;
use App\Services\Media\MediaFiles;
use App\Services\Media\ObjectStorage;
use App\Services\Media\Videos\VideoFailed;
use App\Services\Media\Videos\VideoGeneration;
use App\Services\Media\Videos\VideoProvider;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * generateVideoWorkflow. Generating consumes a credit, so the generation is
 * never started twice: the credit is charged under the job id, the provider
 * advances in short submit and poll steps (one 40 minute activity in
 * Temporal), and a submitting step that was interrupted fails instead of
 * submitting again. The video lands in the media library under the job id;
 * any failure before that gives the credit back.
 */
class GenerateVideo extends Workflow
{
    use RunsMediaJobs;

    public const TYPE = VideoGeneration::WORKFLOW;

    public function __construct(
        private VideoGeneration $videos,
        private Credits $credits,
        private MediaFiles $files,
        private ObjectStorage $storage,
    ) {}

    public function handle(OrchestratorJob $job): Step
    {
        $state = $job->state ?? [];
        $organization = Organization::query()->find($job->organization_id);
        if (! $organization) {
            return Step::fail('Organization not found');
        }
        $body = $job->payload['body'] ?? [];

        return match ($state['phase'] ?? 'start') {
            'start' => $this->start($job, $organization, $body),
            'run' => $this->run($job, $organization, $body, $state['provider'] ?? []),
            'done' => Step::complete(),
        };
    }

    public function maxAttempts(): int
    {
        return 5;
    }

    public function retryDelay(int $attempt): int
    {
        return 30;
    }

    // a slide waits on an image and a voice
    public function leaseSeconds(): int
    {
        return 600;
    }

    public function failed(OrchestratorJob $job, string $error): void
    {
        if (Media::query()->whereKey($job->id)->exists()) {
            return;
        }
        $this->credits->refund((string) $job->organization_id, $job->id);
        $provider = $this->videos->provider((string) ($job->payload['body']['type'] ?? ''));
        if ($provider && $this->storage->enabled()) {
            $this->storage->delete($provider->cleanup($job, $job->state['provider'] ?? []));
        }
    }

    private function start(OrchestratorJob $job, Organization $organization, array $body): Step
    {
        // the charge carries the job id, so a repeated step charges once
        if (! Credit::query()->whereKey($job->id)->exists()) {
            try {
                $this->videos->validate($organization, $body);
            } catch (ValidationException $exception) {
                return Step::fail(collect($exception->errors())->flatten()->first() ?? 'The video request is invalid.');
            } catch (VideoFailed $exception) {
                return Step::fail($exception->getMessage());
            }
            $this->credits->charge($job->id, $organization->id, Credits::AI_VIDEOS, 1);
        }

        return Step::next(['phase' => 'run', 'provider' => []], 0);
    }

    private function run(OrchestratorJob $job, Organization $organization, array $body, array $state): Step
    {
        $provider = $this->videos->provider((string) ($body['type'] ?? ''));
        if (! $provider) {
            return Step::fail('Video type '.($body['type'] ?? '').' not found');
        }
        // a second claim of a submitting step means the last one died during the call
        if (! $provider->retryable($state) && $job->attempts > 1) {
            return Step::fail('Video generation was interrupted while it was submitted. The credit was given back.');
        }

        try {
            $answer = $provider->advance($job, $organization->id, (string) $body['output'], $body['customParams'] ?? [], $state);
            if (isset($answer['state'])) {
                return Step::next(['phase' => 'run', 'provider' => $answer['state']], $answer['delay']);
            }
            $media = $this->save($job, $organization, $provider, $answer);
        } catch (VideoFailed $exception) {
            return Step::fail($exception->getMessage());
        } catch (Throwable $exception) {
            $error = $this->redact($exception->getMessage()) ?: 'Video generation failed';

            return $provider->retryable($state) ? Step::retry($error) : Step::fail($error);
        }

        if ($this->storage->enabled()) {
            $this->storage->delete($provider->cleanup($job, $state));
        }

        return Step::next(['phase' => 'done', 'media_id' => $media->id], 0);
    }

    // The path and the media id come from the job id, so a repeated save
    // overwrites the same file and finds the same row.
    private function save(OrchestratorJob $job, Organization $organization, VideoProvider $provider, array $answer): Media
    {
        $path = 'social-media/'.$organization->id.'/video-'.$job->id.'.mp4';
        $temp = isset($answer['url']) ? $this->files->download($answer['url']) : $this->storage->download($answer['key'], $this->files->maxBytes());
        $this->files->store($temp, $path, ['video/mp4']);

        $media = Media::query()->find($job->id);
        if (! $media) {
            $media = new Media([
                'organization_id' => $organization->id, 'disk_path' => $path, 'original_name' => $provider->identifier().'.mp4',
                'mime_type' => 'video/mp4', 'width' => 0, 'height' => 0, 'file_size' => (int) filesize(Storage::disk('local')->path($path)),
            ]);
            $media->id = $job->id;
            $media->save();
        }

        return $media;
    }
}

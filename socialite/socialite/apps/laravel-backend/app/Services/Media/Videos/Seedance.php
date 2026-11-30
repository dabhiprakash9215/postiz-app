<?php

namespace App\Services\Media\Videos;

use App\Models\Media;
use App\Models\OrchestratorJob;
use App\Services\Media\ObjectStorage;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Seedance 2.0 on Evolink: one task is submitted and polled every ten seconds
 * for up to 30 minutes. Reference images are media of the organization; the
 * library is private, so they are staged in the bucket and handed over as
 * presigned URLs.
 */
class Seedance extends VideoProvider
{
    private const POLL_SECONDS = 10;
    private const TIMEOUT_MINUTES = 30;

    public function __construct(private ObjectStorage $storage) {}

    public function identifier(): string
    {
        return 'seedance';
    }

    public function title(): string
    {
        return 'Seedance 2.0 (Audio + Video)';
    }

    public function trial(): bool
    {
        return false;
    }

    public function available(): bool
    {
        return filled(config('postiz.evolink_api_key'));
    }

    public function rules(): array
    {
        return [
            'customParams.prompt' => ['required', 'string', 'max:5000'],
            'customParams.images' => ['present', 'array', 'max:3'],
            'customParams.images.*.id' => ['required', 'uuid'],
            'customParams.images.*.path' => ['nullable', 'string', 'max:2048'],
        ];
    }

    public function advance(OrchestratorJob $job, string $organizationId, string $output, array $params, array $state): array
    {
        return match ($state['phase'] ?? null) {
            null => $this->stage($job, $organizationId, $params),
            'submit' => $this->submit($job, $output, $params, $state),
            'poll' => $this->poll($state),
        };
    }

    public function retryable(array $state): bool
    {
        return ($state['phase'] ?? null) !== 'submit';
    }

    public function cleanup(OrchestratorJob $job, array $state): array
    {
        return array_map(fn (int $i) => $this->imageKey($job, $i), ($state['images'] ?? 0) ? range(0, $state['images'] - 1) : []);
    }

    private function stage(OrchestratorJob $job, string $organizationId, array $params): array
    {
        $ids = array_column($params['images'] ?? [], 'id');
        if ($ids !== []) {
            throw_unless($this->storage->enabled(), VideoFailed::class, 'Reference images need object storage, which is not configured.');
            $media = Media::query()->where('organization_id', $organizationId)->whereIn('id', $ids)->where('mime_type', 'like', 'image/%')->get()->keyBy('id');
            throw_unless($media->count() === count(array_unique($ids)), VideoFailed::class, 'A reference image was not found in the media library.');
            foreach (array_values($ids) as $i => $id) {
                $this->storage->putFile($this->imageKey($job, $i), Storage::disk('local')->path($media[$id]->disk_path), $media[$id]->mime_type);
            }
        }

        return ['state' => ['phase' => 'submit', 'images' => count($ids)], 'delay' => 0];
    }

    private function submit(OrchestratorJob $job, string $output, array $params, array $state): array
    {
        $images = array_map(fn (int $i) => $this->storage->presign('GET', $this->imageKey($job, $i)), $state['images'] ? range(0, $state['images'] - 1) : []);
        $response = $this->client()->post('https://api.evolink.ai/v1/videos/generations', [
            'model' => $images ? 'seedance-2.0-fast-reference-to-video' : 'seedance-2.0-fast-text-to-video',
            'prompt' => $params['prompt'],
            ...($images ? ['image_urls' => $images] : []),
            'aspect_ratio' => $output === 'horizontal' ? '16:9' : '9:16',
            'duration' => 8,
            'quality' => '720p',
            'generate_audio' => true,
        ]);
        $task = $response->json('id');
        if (! is_string($task) || $task === '') {
            throw new VideoFailed($response->json('error') ? $response->json('error.code').': '.$response->json('error.message') : 'Failed to generate video');
        }

        return ['state' => ['phase' => 'poll', 'images' => $state['images'], 'task' => $task, 'until' => now()->addMinutes(self::TIMEOUT_MINUTES)->getTimestamp()], 'delay' => self::POLL_SECONDS];
    }

    private function poll(array $state): array
    {
        throw_if(now()->getTimestamp() > $state['until'], VideoFailed::class, 'Video generation timed out');
        $response = $this->client()->get('https://api.evolink.ai/v1/tasks/'.rawurlencode($state['task']));
        throw_if($response->serverError() || $response->status() === 429, RuntimeException::class, 'Evolink '.$response->status());
        $status = $response->json('status');
        if ($status === 'completed') {
            $url = $response->json('results.0');
            throw_unless(is_string($url) && $url !== '', VideoFailed::class, 'Video generation succeeded but no video URL returned');

            return ['url' => $url];
        }
        if (in_array($status, ['pending', 'processing'], true)) {
            return ['state' => $state, 'delay' => self::POLL_SECONDS];
        }

        throw new VideoFailed($response->json('error') ? $response->json('error.code').': '.$response->json('error.message') : 'Video generation failed (status '.($status ?? 'unknown').')');
    }

    private function imageKey(OrchestratorJob $job, int $index): string
    {
        return 'video-'.$job->id.'-reference-'.$index;
    }

    private function client(): PendingRequest
    {
        return Http::withToken(config('postiz.evolink_api_key'))->acceptJson()->asJson()->connectTimeout(10)->timeout(30)->withoutRedirecting();
    }
}

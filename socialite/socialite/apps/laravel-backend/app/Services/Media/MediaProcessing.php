<?php

namespace App\Services\Media;

use App\Models\Media;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Normalization of uploads by the media service, ported from MediaService
 * submitProcessing/checkProcessing/failProcessing. The upload marks the media
 * processing and records MEDIA_UPLOADED; the media.process workflow stages the
 * file, submits one job and polls it. A failed run keeps the original file,
 * which every accepted upload type can be published as.
 */
class MediaProcessing
{
    // What every upload is normalized to before a provider ever sees it.
    private const VIDEO_RULES = [
        'short_side_min' => 1080, 'short_side_max' => 1080, 'long_side_max' => 1920,
        'video' => [
            'container' => 'mp4', 'video_codec' => 'h264', 'profile' => 'high', 'pixel_format' => 'yuv420p',
            'fps_max' => 60, 'quality' => 23, 'audio_codec' => 'aac', 'audio_bitrate_kbps' => 128,
            'audio_sample_rate' => 48000, 'faststart' => true,
        ],
    ];

    private const IMAGE_RULES = [
        'short_side_min' => 1, 'short_side_max' => 1080, 'long_side_max' => 1920,
        'image' => ['jpeg_quality' => 90, 'keep_format' => true],
    ];

    private const LIMITS = ['max_input_bytes' => 1073741824, 'max_duration_seconds' => 900, 'timeout_seconds' => 1200];

    // Extension of the normalized file and its content type; anything else is stored as uploaded.
    private const PROCESSABLE = [
        'mp4' => ['video', 'mp4', 'video/mp4'],
        'mov' => ['video', 'mp4', 'video/mp4'],
        'jpg' => ['image', 'jpg', 'image/jpeg'],
        'jpeg' => ['image', 'jpg', 'image/jpeg'],
        'png' => ['image', 'png', 'image/png'],
        'webp' => ['image', 'webp', 'image/webp'],
    ];

    // Formats a post can carry without normalization.
    private const USABLE_AS_IS = ['mp4', 'jpg', 'jpeg', 'png', 'webp', 'gif'];

    public function __construct(private ObjectStorage $storage, private RunPod $runPod, private MediaFiles $files) {}

    public function enabled(): bool
    {
        return $this->storage->enabled() && $this->runPod->enabled('runpod_endpoint_id');
    }

    /** Whether an upload is handed to the processing workflow. */
    public function shouldProcess(Media $media): bool
    {
        return $this->enabled() && $this->processable($media) !== null;
    }

    /**
     * Copies the original to the bucket. Returns false when there is nothing to
     * run: a media that is gone or final is left alone, and one this process
     * cannot normalize is released.
     */
    public function stage(string $mediaId, string $organizationId): bool
    {
        $media = $this->media($mediaId, $organizationId);
        if (! $media || $media->status !== 'processing') {
            return false;
        }

        $processable = $this->processable($media);
        $disk = Storage::disk('local');
        if (! $this->enabled() || ! $processable || ! $disk->exists($media->disk_path)) {
            $this->releaseUnprocessed($media);

            return false;
        }

        $this->storage->putFile($this->keys($media)['source'], $disk->path($media->disk_path), $media->mime_type);

        return true;
    }

    /** Submits the one normalization job and returns its id. Never call it twice for one upload. */
    public function submit(string $mediaId, string $organizationId): ?string
    {
        $media = $this->media($mediaId, $organizationId);
        if (! $media || $media->status !== 'processing') {
            return null;
        }
        [$type, , $contentType] = $this->processable($media) ?? throw new \RuntimeException('This file cannot be processed.');
        $keys = $this->keys($media);

        $jobId = $this->runPod->submit('runpod_endpoint_id', [
            'version' => 1, 'type' => $type, 'reference' => $media->id,
            'source' => ['url' => $this->storage->presign('GET', $keys['source'])],
            'output' => ['url' => $this->storage->presign('PUT', $keys['output']), 'content_type' => $contentType],
            'rules' => $type === 'video' ? self::VIDEO_RULES : self::IMAGE_RULES,
            'limits' => self::LIMITS,
        ]);
        $media->update(['processing_job_id' => $jobId]);

        return $jobId;
    }

    /**
     * Returns true once the record is final. A transport error throws so the
     * poll is retried; a terminal answer marks the media failed and keeps the
     * original usable.
     */
    public function check(string $mediaId, string $organizationId, string $jobId): bool
    {
        $media = $this->media($mediaId, $organizationId);
        // a poll after the record was finalized must not derive the output a second time
        if (! $media || $media->status !== 'processing') {
            return true;
        }
        if (! $this->enabled()) {
            $this->releaseUnprocessed($media);

            return true;
        }

        $job = $this->runPod->status('runpod_endpoint_id', $jobId);
        if ($job['status'] === 'pending') {
            return false;
        }
        $keys = $this->keys($media);
        if ($job['status'] === 'failed') {
            $this->finish($media, ['error' => $job['error']]);
            $this->storage->delete(array_values($keys));

            return true;
        }

        $result = is_array($job['result'] ?? null) ? $job['result'] : null;
        $status = $result['status'] ?? null;
        if (! in_array($status, ['completed', 'unchanged', 'failed'], true)) {
            $this->finish($media, ['error' => 'Unexpected processor result: '.Str::limit(json_encode($result), 500)]);
        } elseif ($status === 'failed') {
            // the stderr tail is the only way to know what ffmpeg objected to
            $failure = $result['failure'] ?? [];
            $this->finish($media, ['error' => mb_substr(implode("\n", array_filter([
                ($failure['code'] ?? 'FAILED').': '.($failure['message'] ?? ''), $failure['stderr_tail'] ?? null,
            ])), 0, 4000)]);
        } elseif ($status === 'unchanged') {
            $this->finish($media, []);
        } else {
            $this->replace($media, $keys['output'], $result['output'] ?? []);
        }
        $this->storage->delete(array_values($keys));

        return true;
    }

    public function fail(string $mediaId, string $organizationId, string $error): void
    {
        if ($media = $this->media($mediaId, $organizationId)) {
            $this->finish($media, ['error' => $error]);
        }
    }

    /** Copies the normalized file over the original; a container change lands under a new name. */
    private function replace(Media $media, string $key, array $output): void
    {
        [, $extension, $contentType] = $this->processable($media);
        $path = preg_replace('/\.[^.\/]+$/', '', $media->disk_path).'.'.$extension;
        $mime = $this->files->store($this->storage->download($key, $this->files->maxBytes()), $path, [$contentType]);
        $previous = $media->disk_path;
        $this->finish($media, [
            'disk_path' => $path, 'mime_type' => $mime,
            'width' => (int) ($output['width'] ?? $media->width), 'height' => (int) ($output['height'] ?? $media->height),
            'file_size' => (int) ($output['bytes'] ?? 0) ?: $media->file_size,
        ]);
        if ($previous !== $path) {
            Storage::disk('local')->delete($previous);
        }
    }

    // Lets go of a media the normalizer will not touch. A source the platforms
    // accept as-is becomes ready; one that only exists to be converted is failed.
    private function releaseUnprocessed(Media $media): void
    {
        $this->finish($media, in_array($this->extension($media), self::USABLE_AS_IS, true) ? [] : ['error' => 'No media processor is available to convert this file']);
    }

    private function finish(Media $media, array $data): void
    {
        $error = $data['error'] ?? null;
        unset($data['error']);
        $media->update($data + ['status' => $error ? 'failed' : 'ready', 'processing_error' => $error ? mb_substr($error, 0, 4000) : null]);
    }

    private function media(string $id, string $organizationId): ?Media
    {
        return Media::query()->where('organization_id', $organizationId)->find($id);
    }

    private function processable(Media $media): ?array
    {
        return self::PROCESSABLE[$this->extension($media)] ?? null;
    }

    private function extension(Media $media): string
    {
        return strtolower(pathinfo($media->disk_path, PATHINFO_EXTENSION));
    }

    private function keys(Media $media): array
    {
        return [
            'source' => 'media-'.$media->id.'-source.'.$this->extension($media),
            'output' => 'media-'.$media->id.'-output.'.($this->processable($media)[1] ?? 'bin'),
        ];
    }
}

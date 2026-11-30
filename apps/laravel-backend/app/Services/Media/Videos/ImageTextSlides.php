<?php

namespace App\Services\Media\Videos;

use App\Models\OrchestratorJob;
use App\Services\Media\MediaAi;
use App\Services\Media\MediaFiles;
use App\Services\Media\MediaProcessing;
use App\Services\Media\ObjectStorage;
use App\Services\Media\RunPod;
use RuntimeException;

/**
 * Image Text Slides: the model breaks the prompt into slides, every slide gets
 * an image (fal) and a voice (ElevenLabs), and the media service renders the
 * crossfaded, subtitled mp4. One slide is produced per step and the slide list
 * lives in the bucket, so no step waits on more than two provider calls.
 */
class ImageTextSlides extends VideoProvider
{
    // How the media processor lays the slides out (postiz-uploader README 4.6).
    private const AUDIO_DELAY_SECONDS = 0.5;
    private const TAIL_SECONDS = 1;
    private const TRANSITION_SECONDS = 0.5;
    private const RENDER_MINUTES = 30;

    public function __construct(
        private ObjectStorage $storage,
        private RunPod $runPod,
        private MediaAi $ai,
        private MediaFiles $files,
        private MediaProcessing $processing,
    ) {}

    public function identifier(): string
    {
        return 'image-text-slides';
    }

    public function title(): string
    {
        return 'Image Text Slides';
    }

    public function trial(): bool
    {
        return true;
    }

    public function available(): bool
    {
        return filled(config('postiz.elevenlabs_api_key')) && $this->processing->enabled()
            && filled(config('postiz.openai_api_key')) && filled(config('postiz.fal_key'));
    }

    public function rules(): array
    {
        return [
            'customParams.voice' => ['required', 'string', 'max:100'],
            'customParams.prompt' => ['required', 'string', 'max:10000'],
        ];
    }

    public function advance(OrchestratorJob $job, string $organizationId, string $output, array $params, array $state): array
    {
        return match ($state['phase'] ?? null) {
            null => $this->plan($job, $params),
            'slide' => $this->slide($job, $output, $params, $state),
            'submit' => $this->submit($job, $output, $state),
            'poll' => $this->poll($job, $state),
        };
    }

    public function retryable(array $state): bool
    {
        return ($state['phase'] ?? null) !== 'submit';
    }

    public function cleanup(OrchestratorJob $job, array $state): array
    {
        $slides = $state['slides'] ?? 0;

        return [
            $this->key($job, 'slides.json'), $this->key($job, 'output.mp4'),
            ...($slides ? array_merge(...array_map(fn (int $i) => [$this->key($job, $i.'.image'), $this->key($job, $i.'.mp3')], range(0, $slides - 1))) : []),
        ];
    }

    private function plan(OrchestratorJob $job, array $params): array
    {
        $slides = $this->ai->slides($params['prompt']);
        throw_if($slides === [], VideoFailed::class, 'No slides could be generated from the prompt');
        $this->storage->putJson($this->key($job, 'slides.json'), $slides);

        return ['state' => ['phase' => 'slide', 'slide' => 0, 'slides' => count($slides)], 'delay' => 0];
    }

    // Running a slide again only overwrites the same two objects.
    private function slide(OrchestratorJob $job, string $output, array $params, array $state): array
    {
        $slides = $this->storage->getJson($this->key($job, 'slides.json'));
        $index = $state['slide'];
        $slide = $slides[$index] ?? throw new RuntimeException('The slide list is incomplete.');

        // the processor only fetches from the bucket, so the generated image is copied there first
        $image = $this->files->download($this->ai->falImage('ideogram/v2', $slide['imagePrompt'], $output === 'vertical'), 120);
        try {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($image) ?: '';
            throw_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), RuntimeException::class, 'fal returned an unsupported image.');
            $this->storage->putFile($this->key($job, $index.'.image'), $image, $mime);
        } finally {
            @unlink($image);
        }
        $voice = $this->ai->speech($params['voice'], $slide['voiceText']);
        $this->storage->putContents($this->key($job, $index.'.mp3'), $voice, 'audio/mpeg');

        // the slide's duration, as the processor derives it
        $slides[$index]['duration'] = $this->mp3Seconds($voice) + self::TAIL_SECONDS;
        $this->storage->putJson($this->key($job, 'slides.json'), $slides);

        return $index + 1 < $state['slides']
            ? ['state' => ['slide' => $index + 1] + $state, 'delay' => 0]
            : ['state' => ['phase' => 'submit', 'slides' => $state['slides']], 'delay' => 0];
    }

    private function submit(OrchestratorJob $job, string $output, array $state): array
    {
        $slides = $this->storage->getJson($this->key($job, 'slides.json'));
        // Cues on the output timeline: every crossfade pulls the next slide forward by the transition
        $cues = [];
        $start = 0.0;
        foreach ($slides as $index => $slide) {
            $end = $index < count($slides) - 1 ? $start + $slide['duration'] - self::TRANSITION_SECONDS : $start + $slide['duration'];
            $cues[] = ['start' => $start, 'end' => $end, 'text' => $slide['voiceText']];
            $start += $slide['duration'] - self::TRANSITION_SECONDS;
        }

        $jobId = $this->runPod->submit('runpod_endpoint_id', [
            'version' => 1, 'type' => 'slideshow', 'reference' => $job->id,
            'slides' => array_map(fn (int $i) => [
                'image' => ['url' => $this->storage->presign('GET', $this->key($job, $i.'.image'))],
                'audio' => ['url' => $this->storage->presign('GET', $this->key($job, $i.'.mp3'))],
            ], array_keys($slides)),
            'frame' => $output === 'vertical' ? ['width' => 1080, 'height' => 1920] : ['width' => 1920, 'height' => 1080],
            'fit' => 'contain',
            'audio_delay_seconds' => self::AUDIO_DELAY_SECONDS,
            'tail_seconds' => self::TAIL_SECONDS,
            'transition_seconds' => self::TRANSITION_SECONDS,
            'subtitles' => ['cues' => $cues, 'style' => ['position' => 'middle']],
            'output' => ['url' => $this->storage->presign('PUT', $this->key($job, 'output.mp4')), 'content_type' => 'video/mp4'],
            'limits' => ['timeout_seconds' => 1500],
        ]);

        return ['state' => ['phase' => 'poll', 'slides' => $state['slides'], 'job' => $jobId, 'until' => now()->addMinutes(self::RENDER_MINUTES)->getTimestamp()], 'delay' => 5];
    }

    private function poll(OrchestratorJob $job, array $state): array
    {
        throw_if(now()->getTimestamp() > $state['until'], VideoFailed::class, 'The slideshow was not rendered in time');
        $status = $this->runPod->status('runpod_endpoint_id', $state['job']);
        if ($status['status'] === 'pending') {
            return ['state' => $state, 'delay' => 5];
        }
        throw_if($status['status'] === 'failed', VideoFailed::class, $status['error'] ?? 'The slideshow failed');

        $result = $status['result'] ?? null;
        if (($result['status'] ?? null) === 'completed') {
            return ['key' => $this->key($job, 'output.mp4')];
        }
        if (($result['status'] ?? null) !== 'failed') {
            throw new VideoFailed('Unexpected processor result: '.mb_substr((string) json_encode($result), 0, 500));
        }

        $failure = $result['failure'] ?? [];
        throw new VideoFailed(mb_substr(implode("\n", array_filter([($failure['code'] ?? 'FAILED').': '.($failure['message'] ?? ''), $failure['stderr_tail'] ?? null])), 0, 4000));
    }

    // The voice is requested as a constant 128 kbps mp3, so its length follows
    // from its size once an ID3 tag is skipped.
    private function mp3Seconds(string $mp3): float
    {
        $offset = 0;
        if (str_starts_with($mp3, 'ID3') && strlen($mp3) >= 10) {
            $offset = 10 + (((ord($mp3[6]) & 0x7F) << 21) | ((ord($mp3[7]) & 0x7F) << 14) | ((ord($mp3[8]) & 0x7F) << 7) | (ord($mp3[9]) & 0x7F));
        }

        return max(0, strlen($mp3) - $offset) * 8 / 128000;
    }

    private function key(OrchestratorJob $job, string $name): string
    {
        return 'video-'.$job->id.'-'.$name;
    }
}

<?php

namespace App\Services\Media\Clipping;

use App\Models\Clipping;
use App\Models\ClippingClip;
use App\Models\Media;
use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Orchestration\Workflows;
use App\Services\Media\Credits;
use App\Services\Media\MediaAi;
use App\Services\Media\MediaFiles;
use App\Services\Media\ObjectStorage;
use App\Services\Media\RunPod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Clipping of a YouTube video into short vertical clips, ported from
 * ClippingService/ClippingRepository. The state lives on the clipping records
 * and the intermediate files in the bucket, so every step only needs ids.
 * The media.clipping and media.clipping-clip workflows drive it.
 */
class ClippingService
{
    public const WORKFLOW = 'media.clipping';
    public const CLIP_WORKFLOW = 'media.clipping-clip';

    // Oxylabs only cuts on whole seconds, so the window is fetched a little wider
    private const WINDOW_PADDING = 2;
    private const MIN_CLIP_SECONDS = 10;
    private const MAX_CLIP_SECONDS = 90;
    // Longer than this no plan pays for, and the transcript stops fitting one prompt
    private const MAX_SOURCE_MINUTES = 180;
    private const MAX_RUNNING = 1;
    private const MAX_STARTS_PER_DAY = 20;
    // What the customer reads when the real reason is not theirs to fix
    public const SOMETHING_WENT_WRONG = 'Something went wrong while clipping this video, the clipping minutes were given back.';

    public function __construct(
        private ObjectStorage $storage,
        private RunPod $runPod,
        private MediaAi $ai,
        private MediaFiles $files,
        private Credits $credits,
    ) {}

    public function enabled(): bool
    {
        return $this->storage->enabled() && $this->runPod->enabled('runpod_ingest_endpoint_id') && $this->runPod->enabled('runpod_clipper_endpoint_id')
            && filled(config('postiz.deepgram_api_key')) && filled(config('postiz.openai_api_key'));
    }

    /** @return array{id: string} */
    public function start(Organization $organization, array $body): array
    {
        abort_unless($this->enabled(), 503, 'Clipping is not available');
        $data = Validator::make($body, [
            'url' => ['required', 'string', 'max:2048'],
            'clips' => ['nullable', 'integer', 'min:1', 'max:10'],
            'fit' => ['nullable', 'in:crop,blur'],
            'integrations' => ['nullable', 'array', 'max:20'],
            'integrations.*' => ['uuid'],
        ])->validate();
        abort_unless($this->isYoutubeUrl($data['url']), 400, 'Only YouTube videos can be clipped');
        abort_if((bool) $organization->is_trailing, 406, 'Clipping is not available in trial mode. To use it now, open '.config('postiz.frontend_url').'/billing and click "End trial and pay now" (this charges the plan immediately). Only an admin or the super admin of the organization can end the trial and pay');
        abort_if($this->balance($organization->id) <= 0, 402, 'No clipping minutes are left on this account for this month.');
        $integrations = array_values(array_unique($data['integrations'] ?? []));
        foreach ($integrations as $integration) {
            abort_unless(SocialConnection::query()->where('organization_id', $organization->id)->whereKey($integration)->exists(), 400, 'Channel '.$integration.' not found');
        }

        // two starts at the same moment would both see nothing running
        $lock = Cache::lock('clippingStart:'.$organization->id, 15);
        abort_unless($lock->get(), 429, 'Another clipping is being started');
        try {
            foreach (Clipping::query()->where('organization_id', $organization->id)->whereNotIn('status', Clipping::FINISHED)->get() as $running) {
                if ($this->isStale($running)) {
                    $this->failClipping($running->id, 'The clipping never finished', true);
                }
            }
            abort_if(Clipping::query()->where('organization_id', $organization->id)->whereNotIn('status', Clipping::FINISHED)->count() >= self::MAX_RUNNING, 429, 'A clipping is already running, wait for it to finish');
            abort_if(Clipping::withTrashed()->where('organization_id', $organization->id)->where('created_at', '>=', now()->subDay())->count() >= self::MAX_STARTS_PER_DAY, 429, 'Too many clippings were started today, try again tomorrow');

            // the record and its workflow are written together, so a clipping never waits on nothing
            $clipping = DB::transaction(function () use ($organization, $data, $integrations): Clipping {
                $clipping = Clipping::query()->create([
                    'organization_id' => $organization->id, 'url' => $data['url'], 'max_clips' => $data['clips'] ?? 5,
                    'fit' => $data['fit'] ?? 'blur', 'integrations' => $integrations,
                ]);
                Workflows::start(self::WORKFLOW, ['clipping_id' => $clipping->id, 'organization_id' => $organization->id], 'clipping_'.$clipping->id);

                return $clipping;
            });
        } finally {
            $lock->release();
        }

        return ['id' => $clipping->id];
    }

    public function get(string $organizationId, string $id): Clipping
    {
        $clipping = Clipping::query()->where('organization_id', $organizationId)->with('clips')->findOrFail($id);
        if ($this->isStale($clipping)) {
            $this->failClipping($id, 'The clipping never finished', true);
            $clipping = Clipping::query()->with('clips')->findOrFail($id);
        }

        return $clipping;
    }

    /** Closes clippings whose workflow is gone (cancelled, or failed before it could close them). */
    public function closeAbandoned(int $limit = 50): int
    {
        $closed = 0;
        foreach (Clipping::query()->whereNotIn('status', Clipping::FINISHED)->where('created_at', '<', now()->subMinutes(5))->orderBy('created_at')->limit($limit)->get() as $clipping) {
            if ($this->isStale($clipping)) {
                $this->failClipping($clipping->id, 'The clipping never finished', true);
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * One job for the whole video: the captions when the video has them, the
     * audio only when it does not. The remaining minutes are the duration limit,
     * so a video that does not fit is refused before anything is paid for.
     */
    public function submitAnalyse(string $clippingId): string
    {
        $clipping = $this->clipping($clippingId);
        $minutes = min($this->balance($clipping->organization_id), self::MAX_SOURCE_MINUTES);
        throw_if($minutes <= 0, ClippingStop::class, 'No clipping minutes are left on this account for this month.');

        // the first answer had no captions that can be trusted, so this time only the audio is asked for
        $audioOnly = $clipping->status === 'transcribing';
        $keys = $this->keys($clippingId);

        return $this->runPod->submit('runpod_ingest_endpoint_id', [
            'version' => 1, 'type' => 'ingest', 'reference' => $clippingId,
            'source' => ['url' => $clipping->url, 'via' => 'oxylabs'],
            ...($audioOnly ? [] : ['transcript' => ['url' => $this->storage->presign('PUT', $keys['transcript']), 'languages' => ['en']]]),
            'audio' => ['url' => $this->storage->presign('PUT', $keys['audio']), 'unless_transcript' => ! $audioOnly],
            'limits' => ['max_duration_seconds' => $minutes * 60],
        ]);
    }

    /**
     * A video that can't be analysed stops the whole clipping. The minutes are
     * charged here, as soon as the real duration is known; "transcribe" says the
     * video had no captions and only the audio was stored.
     *
     * @return array{state: string, transcribe?: bool}
     */
    public function checkAnalyse(string $clippingId, string $jobId): array
    {
        $clipping = $this->clipping($clippingId);
        $job = $this->runPod->status('runpod_ingest_endpoint_id', $jobId);
        if ($job['status'] !== 'completed') {
            return ['state' => $job['status'] === 'pending' ? 'pending' : 'retry'];
        }

        $result = is_array($job['result'] ?? null) ? $job['result'] : [];
        if (($result['status'] ?? null) === 'failed') {
            if ($result['failure']['retryable'] ?? false) {
                return ['state' => 'retry'];
            }
            if (($result['failure']['code'] ?? null) === 'DURATION_TOO_LONG') {
                throw new ClippingStop('This video is '.(int) ceil(($result['source']['duration_seconds'] ?? 0) / 60).' minutes long. It has to fit the clipping minutes left on this account for this month, and '.self::MAX_SOURCE_MINUTES.' minutes at most.');
            }

            throw new ClippingStop($this->failureMessage($result['failure'] ?? null));
        }

        $duration = $result['source']['duration_seconds'] ?? null;
        if (($result['status'] ?? null) !== 'completed' || ! $duration) {
            Log::error('Unexpected clipping analyse result', ['clipping_id' => $clippingId, 'result' => $this->redact(json_encode($result))]);

            throw new ClippingStop(self::SOMETHING_WENT_WRONG);
        }
        throw_if(empty($result['transcript']) && empty($result['audio']), ClippingStop::class, 'This video has no captions and no audio.');

        // Only YouTube's own captions are in the language that is spoken; an
        // uploaded track can be a translation, so the audio is asked for instead
        if (! empty($result['transcript']) && ($result['transcript']['origin'] ?? null) !== 'auto_generated') {
            $clipping->update(['status' => 'transcribing']);

            return ['state' => 'retry'];
        }

        // Charged first and checked after: the clipping id is the id of the
        // charge, so a repeated poll charges once and reads the same balance
        $minutes = (int) ceil($duration / 60);
        $this->credits->charge($clippingId, $clipping->organization_id, Credits::CLIPPING_MINUTES, $minutes);
        throw_if($this->balance($clipping->organization_id) < 0, ClippingStop::class, 'This video is '.$minutes.' minutes long, more than the clipping minutes left on this account for this month.');

        $clipping->update([
            'title' => mb_substr((string) ($result['source']['title'] ?? '') ?: $clipping->url, 0, 255),
            ...(is_string($result['source']['thumbnail_url'] ?? null) ? ['thumbnail' => $result['source']['thumbnail_url']] : []),
            // rounded up, the window of the last clip must reach the real end
            'duration' => (int) ceil($duration),
            'credits_id' => $clippingId,
        ]);

        return ['state' => 'done', 'transcribe' => empty($result['transcript'])];
    }

    /** The video has no captions: the transcriber fetches the audio itself. */
    public function transcribe(string $clippingId): void
    {
        $clipping = $this->clipping($clippingId);
        $clipping->update(['status' => 'transcribing']);
        $keys = $this->keys($clippingId);
        $this->storage->putJson($keys['transcript'], $this->ai->transcribeUrl($this->storage->presign('GET', $keys['audio'])));
    }

    /**
     * Returns the ids of the clips to render. A repeat after the clips were
     * stored returns the same ones instead of asking the model again.
     *
     * @return list<string>
     */
    public function pickClips(string $clippingId): array
    {
        $clipping = $this->clipping($clippingId);
        if ($clipping->clips->isNotEmpty()) {
            return $clipping->clips->pluck('id')->all();
        }
        $clipping->update(['status' => 'picking']);

        $transcript = $this->storage->getJson($this->keys($clippingId)['transcript']) ?? [];
        $segments = array_values($transcript['segments'] ?? []);
        throw_if($segments === [], ClippingStop::class, 'No speech was found in this video.');

        $clips = [];
        foreach ($this->ai->pickClips($clipping->title ?? '', $transcript['language'] ?? 'en', $segments, $clipping->max_clips) as $clip) {
            $from = $clip['from'] ?? null;
            $to = $clip['to'] ?? null;
            if (! $this->isWhole($from) || ! $this->isWhole($to) || $from < 0 || $to >= count($segments) || $from > $to) {
                continue;
            }
            // a clip that runs over ends on the last line that still fits instead of being lost
            while ($to > $from && $segments[$to]['end'] - $segments[$from]['start'] > self::MAX_CLIP_SECONDS) {
                $to--;
            }
            $candidate = ['title' => mb_substr((string) ($clip['title'] ?? ''), 0, 255), 'content' => (string) ($clip['content'] ?? ''), 'start' => (float) $segments[$from]['start'], 'end' => (float) $segments[$to]['end']];
            $length = $candidate['end'] - $candidate['start'];
            $overlaps = collect($clips)->contains(fn (array $p) => $candidate['start'] < $p['end'] && $p['start'] < $candidate['end']);
            if ($length >= self::MIN_CLIP_SECONDS && $length <= self::MAX_CLIP_SECONDS && ! $overlaps) {
                $clips[] = $candidate;
            }
        }
        $clips = array_slice($clips, 0, $clipping->max_clips);
        throw_if($clips === [], ClippingStop::class, 'No part of this video works as a short clip.');

        // Only one attempt may store clips: the clipping row is locked first,
        // so a second attempt waits and then finds the clips of the first
        $ids = DB::transaction(function () use ($clippingId, $clips): array {
            Clipping::query()->whereKey($clippingId)->lockForUpdate()->first();
            $existing = ClippingClip::query()->where('clipping_id', $clippingId)->orderBy('start')->pluck('id')->all();
            if ($existing !== []) {
                return $existing;
            }

            return array_map(fn (array $clip) => ClippingClip::query()->create(['clipping_id' => $clippingId] + $clip)->id, $clips);
        });
        $clipping->update(['status' => 'rendering']);

        return $ids;
    }

    /** Only the window of the clip is downloaded, never the whole video. */
    public function submitClipFetch(string $clipId): string
    {
        $clip = $this->clip($clipId);
        $end = (int) ceil($clip->end) + self::WINDOW_PADDING;

        return $this->runPod->submit('runpod_ingest_endpoint_id', [
            'version' => 1, 'type' => 'ingest', 'reference' => $clipId,
            'source' => [
                'url' => $clip->clipping->url, 'via' => 'oxylabs',
                // a crop keeps about a third of the width, so it needs the taller rendition
                'max_height' => $clip->clipping->fit === 'crop' ? 1080 : 720,
                'start_seconds' => max(0, (int) floor($clip->start) - self::WINDOW_PADDING),
                'end_seconds' => $clip->clipping->duration ? min($clip->clipping->duration, $end) : $end,
            ],
            'video' => ['url' => $this->storage->presign('PUT', $this->clipKeys($clipId)['source'])],
        ]);
    }

    /** @return array{state: string} a clip that can't be fetched is recorded as failed and never throws */
    public function checkClipFetch(string $clipId, string $jobId): array
    {
        $clip = ClippingClip::query()->with('clipping')->find($clipId);
        if (! $clip) {
            return ['state' => 'failed'];
        }
        $job = $this->runPod->status('runpod_ingest_endpoint_id', $jobId);
        if ($job['status'] !== 'completed') {
            return ['state' => $job['status'] === 'pending' ? 'pending' : 'retry'];
        }

        $result = is_array($job['result'] ?? null) ? $job['result'] : [];
        if (($result['status'] ?? null) === 'failed' && ($result['failure']['retryable'] ?? false)) {
            return ['state' => 'retry'];
        }
        if (($result['status'] ?? null) !== 'completed' || empty($result['video'])) {
            if (empty($result['failure'])) {
                Log::error('Unexpected clip fetch result', ['clip_id' => $clipId, 'result' => $this->redact(json_encode($result))]);
            }
            $this->failClip($clipId, empty($result['failure']) ? 'The clip could not be downloaded' : $this->failureMessage($result['failure']), true);

            return ['state' => 'failed'];
        }

        // every time of the fetched file is relative to the start of the window
        $clip->update(['trim_start' => (int) ($result['source']['trim']['start_seconds'] ?? max(0, (int) floor($clip->start) - self::WINDOW_PADDING))]);

        return ['state' => 'done'];
    }

    /**
     * The words of the captions on the timeline of the fetched window. Captions
     * that only time whole lines can't highlight words, so the short window is
     * transcribed instead.
     */
    public function captionClip(string $clipId): void
    {
        $clip = $this->clip($clipId);
        $keys = $this->clipKeys($clipId);
        $trimStart = $clip->trim_start ?? 0;
        $transcript = $this->storage->getJson($this->keys($clip->clipping_id)['transcript']) ?? [];

        $words = ($transcript['word_level'] ?? false)
            ? array_values(array_map(fn (array $word) => [
                'text' => $word['text'], 'start' => max(0, $word['start'] - $trimStart), 'end' => max(0, $word['end'] - $trimStart),
            ], array_filter($transcript['words'] ?? [], fn (array $word) => $word['end'] > $clip->start && $word['start'] < $clip->end)))
            : $this->ai->transcribeUrl($this->storage->presign('GET', $keys['source']))['words'];

        $this->storage->putJson($keys['words'], $words);
    }

    public function submitClipRender(string $clipId): string
    {
        $clip = $this->clip($clipId);
        $keys = $this->clipKeys($clipId);
        $trimStart = $clip->trim_start ?? 0;
        $words = $this->storage->getJson($keys['words']) ?? [];

        return $this->runPod->submit('runpod_clipper_endpoint_id', [
            'version' => 1, 'type' => 'clip', 'reference' => $clipId,
            'source' => ['url' => $this->storage->presign('GET', $keys['source'])],
            'clips' => [[
                'reference' => $clipId,
                'start_seconds' => max(0, $clip->start - $trimStart),
                'end_seconds' => $clip->end - $trimStart,
                'output' => ['url' => $this->storage->presign('PUT', $keys['output'])],
            ]],
            // without face tracking a centre crop can cut the speaker out, the
            // whole picture over a blurred copy of itself never does
            'frame' => ['width' => 1080, 'height' => 1920, 'fit' => $clip->clipping->fit === 'crop' ? 'crop' : 'blur'],
            ...($words ? ['captions' => ['words' => $words]] : []),
        ]);
    }

    /** @return array{state: string} */
    public function checkClipRender(string $clipId, string $jobId): array
    {
        $clip = ClippingClip::query()->with('clipping')->find($clipId);
        if (! $clip) {
            return ['state' => 'failed'];
        }
        // a repeated poll after the media was saved must not save it twice
        if ($clip->status === 'completed') {
            return ['state' => 'done'];
        }
        $job = $this->runPod->status('runpod_clipper_endpoint_id', $jobId);
        if ($job['status'] !== 'completed') {
            return ['state' => $job['status'] === 'pending' ? 'pending' : 'retry'];
        }

        $rendered = $job['result']['clips'][0] ?? null;
        $failure = $rendered['failure'] ?? $job['result']['failure'] ?? null;
        if (($rendered['status'] ?? null) !== 'completed') {
            if ($failure['retryable'] ?? false) {
                return ['state' => 'retry'];
            }
            if (! $failure) {
                Log::error('Unexpected clip render result', ['clip_id' => $clipId, 'result' => $this->redact(json_encode($job['result'] ?? null))]);
            }
            $this->failClip($clipId, $failure ? $this->failureMessage($failure) : 'The clip could not be rendered', true);

            return ['state' => 'failed'];
        }

        // The rendered file is copied to the media library under a path made
        // from the clip id, so a repeated poll overwrites the same file and
        // finds the same media row instead of saving it twice
        $keys = $this->clipKeys($clipId);
        $organizationId = $clip->clipping->organization_id;
        $path = 'social-media/'.$organizationId.'/clip-'.$clipId.'.mp4';
        if (! $clip->media_id) {
            $this->files->store($this->storage->download($keys['output'], $this->files->maxBytes()), $path, ['video/mp4']);
        }
        DB::transaction(function () use ($clip, $organizationId, $path, $rendered): void {
            $media = $clip->media_id ? Media::query()->find($clip->media_id) : null;
            $media ??= Media::query()->firstOrCreate(['disk_path' => $path], [
                'organization_id' => $organizationId, 'original_name' => mb_substr($clip->title.'.mp4', 0, 255),
                'mime_type' => 'video/mp4', 'width' => 1080, 'height' => 1920, 'alt' => $clip->title,
                'file_size' => (int) ($rendered['output']['bytes'] ?? 0),
            ]);
            $clip->update(['media_id' => $media->id, 'status' => 'completed', 'error' => null]);
        });

        $this->storage->delete([$keys['source'], $keys['words'], $keys['output']]);

        return ['state' => 'done'];
    }

    /** "customer" says the reason was written for the customer; anything else is logged and replaced. */
    public function failClip(string $clipId, string $error, bool $customer = false): void
    {
        $clip = ClippingClip::query()->find($clipId);
        // the first reason is the specific one
        if (! $clip || $clip->status !== 'pending') {
            return;
        }
        if (! $customer) {
            Log::error('Clip failed', ['clip_id' => $clipId, 'error' => $this->redact($error)]);
        }
        $this->storage->delete(array_values($this->clipKeys($clipId)));
        ClippingClip::query()->whereKey($clipId)->where('status', 'pending')
            ->update(['status' => 'failed', 'error' => $customer ? mb_substr($error, 0, 4000) : 'The clip could not be rendered']);
    }

    /**
     * Every rendered clip becomes a draft on the next free slot of the chosen
     * channels; nothing is scheduled without the customer looking at it.
     */
    public function createDrafts(string $clippingId): void
    {
        $clipping = Clipping::query()->with('clips')->find($clippingId);
        if (! $clipping || ! $clipping->integrations) {
            return;
        }
        $channels = SocialConnection::query()->where('organization_id', $clipping->organization_id)
            ->whereIn('id', $clipping->integrations)->where('disabled', false)->connected()->get();
        if ($channels->isEmpty()) {
            return;
        }

        foreach ($clipping->clips as $clip) {
            if ($clip->status !== 'completed' || $clip->drafted_at || ! $clip->media_id) {
                continue;
            }
            $date = $this->findFreeDateTime($clipping->organization_id);

            // Claimed before any draft exists and never given back: a missing
            // draft costs less than a double one, the clip is in the library either way
            if (ClippingClip::query()->whereKey($clip->id)->whereNull('drafted_at')->update(['drafted_at' => now()]) !== 1) {
                continue;
            }

            // one channel at a time, so a channel that fails does not take the rest along
            foreach ($channels as $channel) {
                try {
                    DB::transaction(function () use ($clipping, $clip, $channel, $date): void {
                        $post = Post::query()->create([
                            'organization_id' => $clipping->organization_id, 'social_connection_id' => $channel->id,
                            'group_key' => (string) Str::uuid(), 'content' => $clip->content, 'state' => 'DRAFT', 'publish_date' => $date,
                        ]);
                        $post->attachments()->sync([$clip->media_id => ['position' => 0, 'alt' => $clip->title]]);
                    });
                } catch (Throwable $exception) {
                    Log::error('Could not draft a clip', ['clip_id' => $clip->id, 'channel_id' => $channel->id, 'error' => $exception->getMessage()]);
                }
            }
        }
    }

    public function finishClipping(string $clippingId): void
    {
        $clipping = Clipping::query()->with('clips')->find($clippingId);
        if (! $clipping) {
            return;
        }
        if (! $clipping->clips->contains('status', 'completed')) {
            $this->failClipping($clippingId, 'No clip could be rendered', true);

            return;
        }

        ClippingClip::query()->where('clipping_id', $clippingId)->where('status', 'pending')->update(['status' => 'failed', 'error' => 'The clip could not be rendered']);
        $this->removeFiles($clipping);
        $clipping->update(['status' => 'completed', 'error' => null]);
    }

    /** The minutes are given back only when the customer got nothing for them. */
    public function failClipping(string $clippingId, string $error, bool $customer = false): void
    {
        $clipping = Clipping::query()->with('clips')->find($clippingId);
        if (! $clipping) {
            return;
        }
        if (! $customer) {
            Log::error('Clipping failed', ['clipping_id' => $clippingId, 'error' => $this->redact($error)]);
        }

        $this->removeFiles($clipping);
        ClippingClip::query()->where('clipping_id', $clippingId)->where('status', 'pending')->update(['status' => 'failed', 'error' => 'The clip could not be rendered']);

        $rendered = $clipping->clips->contains('status', 'completed');
        // the charge carries the id of the clipping, so it is found even when the
        // poll that made it died before it could store credits_id
        if (! $rendered) {
            $this->credits->refund($clipping->organization_id, $clippingId);
        }
        $clipping->update([
            'status' => $rendered ? 'completed' : 'failed',
            'error' => $customer ? mb_substr($error, 0, 4000) : ($rendered ? 'Something went wrong after the clips were made.' : self::SOMETHING_WENT_WRONG),
            ...($rendered ? [] : ['credits_id' => null]),
        ]);
    }

    /** Removes provider URLs (presigned, as good as a key while they live) from a message. */
    public function redact(string|false|null $message): string
    {
        return mb_substr(preg_replace('~https?://[^\s"\'\\\\]+~', '[url]', (string) $message), 0, 1000);
    }

    // A workflow that is gone (cancelled, or failed before it could close the
    // record) leaves the clipping running forever; it is closed and refunded
    private function isStale(Clipping $clipping): bool
    {
        return ! in_array($clipping->status, Clipping::FINISHED, true)
            && ! OrchestratorJob::query()->where('unique_key', 'clipping_'.$clipping->id)->whereIn('status', OrchestratorJob::LIVE)->exists();
    }

    // Minutes the organization can still spend. An install without metering
    // has nothing to meter against.
    private function balance(string $organizationId): int
    {
        return $this->credits->balance($organizationId, Credits::CLIPPING_MINUTES) ?? self::MAX_SOURCE_MINUTES;
    }

    // The media service only fetches from YouTube; anything else would cost a job to be told so
    private function isYoutubeUrl(string $url): bool
    {
        $parts = parse_url($url);

        return in_array($parts['scheme'] ?? '', ['http', 'https'], true) && ! isset($parts['user'])
            && preg_match('/(^|\.)(youtube\.com|youtu\.be)$/i', $parts['host'] ?? '') === 1;
    }

    private function failureMessage(?array $failure): string
    {
        return match ($failure['code'] ?? null) {
            'SOURCE_UNAVAILABLE' => 'This video is private, removed, or restricted by age or region, so it cannot be clipped.',
            'UNSUPPORTED_INPUT' => 'This link is not a video that can be clipped. Live streams are not supported.',
            default => (function () use ($failure): string {
                // the message and the stderr tail can carry presigned urls
                Log::error('Clipping job failed', ['failure' => $this->redact(json_encode($failure))]);

                return 'The video could not be processed ('.($failure['code'] ?? 'FAILED').').';
            })(),
        };
    }

    // Next free slot of the organization at the default posting times (minutes
    // after midnight UTC), searched for up to a year
    private function findFreeDateTime(string $organizationId): CarbonImmutable
    {
        $times = [120, 400, 700];
        $day = CarbonImmutable::now('UTC')->startOfDay();
        for ($checked = 0; $checked <= 365; $checked++, $day = $day->addDay()) {
            $slots = array_map(fn (int $minutes) => $day->addMinutes($minutes), $times);
            $taken = Post::query()->where('organization_id', $organizationId)->whereIn('publish_date', $slots)->pluck('publish_date')
                ->map(fn ($date) => $date->getTimestamp())->all();
            $free = array_filter($slots, fn (CarbonImmutable $slot) => $slot->isFuture() && ! in_array($slot->getTimestamp(), $taken, true));
            if ($free !== []) {
                return reset($free);
            }
        }

        return $day->addMinutes($times[0]);
    }

    private function removeFiles(Clipping $clipping): void
    {
        $keys = array_values($this->keys($clipping->id));
        // a clip that did not make it can still have files behind it
        foreach ($clipping->clips->where('status', '!=', 'completed') as $clip) {
            array_push($keys, ...array_values($this->clipKeys($clip->id)));
        }
        $this->storage->delete($keys);
    }

    private function isWhole(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && floor($value) == $value;
    }

    private function clipping(string $id): Clipping
    {
        return Clipping::query()->with('clips')->find($id) ?? throw new ClippingStop('Clipping not found');
    }

    private function clip(string $id): ClippingClip
    {
        return ClippingClip::query()->with('clipping')->find($id) ?? throw new ClippingStop('Clip not found');
    }

    // Every intermediate file is a flat key made from an id
    private function keys(string $clippingId): array
    {
        return ['transcript' => 'clipping-'.$clippingId.'-transcript.json', 'audio' => 'clipping-'.$clippingId.'-audio.ogg'];
    }

    private function clipKeys(string $clipId): array
    {
        return ['source' => 'clip-'.$clipId.'-source.mp4', 'words' => 'clip-'.$clipId.'-words.json', 'output' => 'clip-'.$clipId.'.mp4'];
    }
}

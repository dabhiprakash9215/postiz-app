<?php

namespace App\Services\Media\Videos;

use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Orchestration\Workflows;
use App\Services\Media\Credits;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * AI video generation (MediaService.startGenerateVideo/getGenerateVideoStatus/
 * generateVideo). Generating takes minutes, so it runs in the
 * media.generate-video workflow and the caller polls the status by job id.
 * The job id carries the organization, so one organization can't poll another's job.
 */
class VideoGeneration
{
    public const WORKFLOW = 'media.generate-video';

    private const PROVIDERS = [Seedance::class, ImageTextSlides::class];

    public function __construct(private Credits $credits) {}

    /** @return list<VideoProvider> the generators this install can run */
    public function providers(): array
    {
        return array_values(array_filter(array_map(fn (string $class) => app($class), self::PROVIDERS), fn (VideoProvider $provider) => $provider->available()));
    }

    public function provider(string $identifier): ?VideoProvider
    {
        return collect($this->providers())->first(fn (VideoProvider $provider) => $provider->identifier() === $identifier);
    }

    /**
     * Validates a request against the generator, the trial and the credits.
     * Throws a ValidationException for bad input and VideoFailed (with the HTTP
     * status as its code) for a refusal.
     *
     * @return array{type: string, output: string, customParams: array}
     */
    public function validate(Organization $organization, array $body): array
    {
        $base = Validator::make($body, [
            'type' => ['required', 'string', Rule::in(array_map(fn (VideoProvider $provider) => $provider->identifier(), $this->providers()))],
            'output' => ['required', Rule::in(['vertical', 'horizontal'])],
            'customParams' => ['nullable', 'array'],
        ])->validate();
        $provider = $this->provider($base['type']);
        $params = Validator::make($body, $provider->rules())->validate()['customParams'] ?? [];

        $balance = $this->credits->balance($organization->id, Credits::AI_VIDEOS);
        throw_if($balance !== null && $balance <= 0, VideoFailed::class, 'No AI video credits are available on this account.', 402);
        throw_if(! $provider->trial() && $organization->is_trailing, VideoFailed::class,
            'This video is not available in trial mode. To use it now, open '.config('postiz.frontend_url').'/billing and click "End trial and pay now" (this charges the plan immediately). Only an admin or the super admin of the organization can end the trial and pay', 406);

        return ['type' => $base['type'], 'output' => $base['output'], 'customParams' => $params];
    }

    /**
     * Starts a generation; validated here as well as in the workflow so bad
     * input fails before a job exists.
     *
     * @return array{jobId: string}
     */
    public function start(Organization $organization, array $body): array
    {
        $body = $this->validate($organization, $body);
        $jobId = 'video_'.$organization->id.'_'.Str::random(10);
        Workflows::start(self::WORKFLOW, ['organization_id' => $organization->id, 'body' => $body], $jobId);

        return ['jobId' => $jobId];
    }

    /** @return array{status: string, id?: string, error?: string} pending, completed with the media id, or failed */
    public function status(Organization $organization, string $jobId): array
    {
        $job = str_starts_with($jobId, 'video_'.$organization->id.'_')
            ? OrchestratorJob::query()->where('unique_key', $jobId)->where('type', self::WORKFLOW)->where('organization_id', $organization->id)->first()
            : null;
        abort_unless($job, 404, 'Video job not found');

        return match (true) {
            $job->status === OrchestratorJob::COMPLETED && isset($job->state['media_id']) => ['status' => 'completed', 'id' => $job->state['media_id']],
            $job->isLive() => ['status' => 'pending'],
            default => ['status' => 'failed', 'error' => $job->last_error ?: 'Video generation failed'],
        };
    }
}

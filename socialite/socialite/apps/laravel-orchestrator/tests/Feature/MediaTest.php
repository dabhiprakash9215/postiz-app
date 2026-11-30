<?php

namespace Tests\Feature;

use App\Models\Clipping as ClippingRecord;
use App\Models\ClippingClip as ClipRecord;
use App\Models\Credit;
use App\Models\Media;
use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Orchestration\SafeUrl;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Runner;
use App\Orchestrator\Media\Clipping;
use App\Orchestrator\Media\ClippingClip;
use App\Orchestrator\Media\GenerateVideo;
use App\Orchestrator\Media\ProcessMedia;
use App\Services\Media\Clipping\ClippingService;
use App\Services\Media\Videos\VideoFailed;
use App\Services\Media\Videos\VideoGeneration;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaTest extends TestCase
{
    use DatabaseTransactions;

    private const R2 = 'https://r2.example.test/media/';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private Organization $organization;

    /** @var array<string, string> the fake bucket */
    private array $objects = [];

    /** @var list<array{endpoint: string, input: array}> */
    private array $submitted = [];

    /** @var Closure(string): array RunPod status body by job id */
    private Closure $status;

    private string $disk;

    protected function tearDown(): void
    {
        (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->disk);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        // a root of its own: Storage::fake's shared directory is wiped by any other test run
        Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->disk = sys_get_temp_dir().'/postiz-media-test-'.Str::random(12)]));
        Http::preventStrayRequests();
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.cloudflare_endpoint' => 'https://r2.example.test', 'postiz.cloudflare_bucketname' => 'media',
            'postiz.cloudflare_access_key' => 'r2-access', 'postiz.cloudflare_secret_access_key' => 'r2-secret-value',
            'postiz.runpod_api_key' => 'runpod-secret-key', 'postiz.runpod_endpoint_id' => 'normalize',
            'postiz.runpod_ingest_endpoint_id' => 'ingest', 'postiz.runpod_clipper_endpoint_id' => 'clipper',
            'postiz.deepgram_api_key' => 'deepgram-secret', 'postiz.openai_api_key' => 'openai-secret',
            'postiz.evolink_api_key' => 'evolink-secret', 'postiz.ai_video_credits' => null, 'postiz.clipping_minutes' => null,
        ]);
        $this->status = fn (string $id) => ['id' => $id, 'status' => 'IN_PROGRESS'];
        $this->organization = Organization::create(['name' => 'Media']);
    }

    public function test_an_upload_is_staged_submitted_once_polled_and_replaced_in_place(): void
    {
        $this->fakeServices();
        $media = $this->upload();
        $this->status = fn (string $id) => ['id' => $id, 'status' => 'IN_PROGRESS'];

        $event = Workflows::emit(Workflows::MEDIA_UPLOADED, ['media_id' => $media->id, 'organization_id' => $this->organization->id]);
        $this->assertSame('completed', $this->runner()->runOne($event->id)['outcome']);
        $job = OrchestratorJob::query()->where('type', ProcessMedia::TYPE)->sole();
        $this->assertSame(['media_id' => $media->id, 'organization_id' => $this->organization->id], $job->payload);

        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $this->assertArrayHasKey('media-'.$media->id.'-source.png', $this->objects, 'The original is staged in the bucket.');
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $this->assertCount(1, $this->submitted);
        $this->assertSame('image', $this->submitted[0]['input']['type']);
        $this->assertSame($media->id, $this->submitted[0]['input']['reference']);
        $jobId = $job->refresh()->state['job'];
        $this->assertSame($jobId, $media->refresh()->processing_job_id);
        $this->assertStringNotContainsString('r2-secret-value', json_encode($job->state).json_encode($job->payload));

        $this->travel(1)->minutes();
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome'], 'A pending job is polled again.');
        $this->assertSame('processing', $media->refresh()->status);

        $this->objects['media-'.$media->id.'-output.png'] = base64_decode(self::PNG).'normalized';
        $this->status = fn (string $id) => ['id' => $id, 'status' => 'COMPLETED', 'output' => [
            'version' => 1, 'reference' => $media->id, 'status' => 'completed', 'actions' => ['resize'],
            'output' => ['width' => 1080, 'height' => 720, 'bytes' => 77, 'content_type' => 'image/png'],
        ]];
        $this->travel(1)->minutes();
        $this->assertSame('completed', $this->runner()->runOne($job->id)['outcome']);

        $media->refresh();
        $this->assertSame(['ready', null, 1080, 720, 77], [$media->status, $media->processing_error, $media->width, $media->height, $media->file_size]);
        $this->assertStringEndsWith('normalized', Storage::disk('local')->get($media->disk_path));
        $this->assertSame([], $this->objects, 'Staged objects are removed.');
        $this->assertCount(1, $this->submitted, 'The job is submitted exactly once.');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.runpod.ai') && $request->hasHeader('Authorization', 'Bearer runpod-secret-key'));
    }

    public function test_a_failed_submit_releases_the_media_as_failed_and_is_never_retried(): void
    {
        $this->fakeServices(['https://api.runpod.ai/v2/normalize/run' => Http::response('queue down', 500)]);
        $media = $this->upload();
        $job = Workflows::start(ProcessMedia::TYPE, ['media_id' => $media->id, 'organization_id' => $this->organization->id]);

        $this->runner()->runOne($job->id);
        $this->assertSame('failed', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame(['failed', 'RunPod 500: queue down'], [$media->refresh()->status, $media->processing_error]);
        $this->assertSame('failed', $media->forEditor(request())['status'], 'The editor sees the real status.');
        Http::assertSentCount(2); // the staging PUT and one submit
        $this->assertSame(base64_decode(self::PNG), Storage::disk('local')->get($media->disk_path), 'The original is kept.');
    }

    public function test_a_submit_reclaimed_after_a_crash_is_not_sent_again(): void
    {
        $this->fakeServices();
        $media = $this->upload();
        $job = Workflows::start(ProcessMedia::TYPE, ['media_id' => $media->id, 'organization_id' => $this->organization->id]);
        // The worker died during the submit call: the queue may hold the job already.
        OrchestratorJob::query()->whereKey($job->id)->update([
            'state' => json_encode(['phase' => 'submit']), 'status' => OrchestratorJob::RUNNING, 'attempts' => 1,
            'lease_id' => (string) Str::uuid(), 'leased_until' => now()->subSecond(),
        ]);

        $this->assertSame('failed', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame([], $this->submitted);
        $this->assertSame(['failed', 'Could not submit job'], [$media->refresh()->status, $media->processing_error]);
    }

    public function test_processing_times_out_after_an_hour_and_a_terminal_answer_keeps_the_original(): void
    {
        $this->fakeServices();
        $slow = $this->upload();
        $job = Workflows::start(ProcessMedia::TYPE, ['media_id' => $slow->id, 'organization_id' => $this->organization->id]);
        $this->runner()->runOne($job->id);
        $this->runner()->runOne($job->id);
        $this->travel(61)->minutes();
        $this->assertSame('failed', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame(['failed', 'Processing timed out'], [$slow->refresh()->status, $slow->processing_error]);

        $broken = $this->upload();
        $job = Workflows::start(ProcessMedia::TYPE, ['media_id' => $broken->id, 'organization_id' => $this->organization->id]);
        $this->runner()->runOne($job->id);
        $this->runner()->runOne($job->id);
        $this->status = fn (string $id) => ['id' => $id, 'status' => 'COMPLETED', 'output' => [
            'status' => 'failed', 'failure' => ['code' => 'DECODE_FAILED', 'message' => 'bad frame', 'retryable' => false, 'stderr_tail' => 'moov atom not found'],
        ]];
        $this->travel(1)->minutes();
        $this->assertSame('completed', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame(['failed', "DECODE_FAILED: bad frame\nmoov atom not found"], [$broken->refresh()->status, $broken->processing_error]);
        $this->assertSame(base64_decode(self::PNG), Storage::disk('local')->get($broken->disk_path));
    }

    public function test_a_video_charges_one_credit_submits_once_polls_and_lands_in_the_library(): void
    {
        config(['postiz.ai_video_credits' => 2]);
        $this->app->instance(SafeUrl::class, $this->resolver(['cdn.evolink.test' => ['93.184.216.34']]));
        $polls = 0;
        $this->fakeServices([
            'https://api.evolink.ai/v1/videos/generations' => Http::response(['id' => 'task-1']),
            'https://api.evolink.ai/v1/tasks/task-1' => function () use (&$polls) {
                return Http::response(++$polls < 2 ? ['status' => 'processing'] : ['status' => 'completed', 'results' => ['https://cdn.evolink.test/v.mp4']]);
            },
            'https://cdn.evolink.test/*' => fn () => Http::response($this->mp4()),
        ]);
        $videos = app(VideoGeneration::class);

        $start = $videos->start($this->organization, ['type' => 'seedance', 'output' => 'vertical', 'customParams' => ['prompt' => 'A fox', 'images' => []]]);
        $this->assertStringStartsWith('video_'.$this->organization->id.'_', $start['jobId']);
        $this->assertSame(['status' => 'pending'], $videos->status($this->organization, $start['jobId']));
        $job = OrchestratorJob::query()->where('unique_key', $start['jobId'])->sole();

        $this->drive(5);

        $media = Media::query()->findOrFail($job->id);
        $this->assertSame(['status' => 'completed', 'id' => $media->id], $videos->status($this->organization, $start['jobId']));
        $this->assertSame(['video/mp4', $this->organization->id], [$media->mime_type, $media->organization_id]);
        $this->assertTrue(Storage::disk('local')->exists($media->disk_path));
        $this->assertSame(1, (int) Credit::query()->where('organization_id', $this->organization->id)->sum('credits'));
        Http::assertSentCount(4); // submit, two polls, download
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/generations') && $request['aspect_ratio'] === '9:16' && $request->hasHeader('Authorization', 'Bearer evolink-secret'));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $videos->status(Organization::create(['name' => 'Other']), $start['jobId']);
    }

    public function test_a_failed_or_interrupted_video_gives_the_credit_back_and_never_resubmits(): void
    {
        config(['postiz.ai_video_credits' => 1]);
        $this->fakeServices([
            'https://api.evolink.ai/v1/videos/generations' => Http::response(['id' => 'task-2']),
            'https://api.evolink.ai/v1/tasks/task-2' => Http::response(['status' => 'failed', 'error' => ['code' => 'content_policy', 'message' => 'Rejected']]),
        ]);
        $videos = app(VideoGeneration::class);
        $failed = $videos->start($this->organization, ['type' => 'seedance', 'output' => 'horizontal', 'customParams' => ['prompt' => 'A fox', 'images' => []]]);
        $this->drive(4);
        $this->assertSame(['status' => 'failed', 'error' => 'content_policy: Rejected'], $videos->status($this->organization, $failed['jobId']));
        $this->assertSame(0, Credit::query()->count(), 'The credit is given back.');

        $interrupted = $videos->start($this->organization, ['type' => 'seedance', 'output' => 'horizontal', 'customParams' => ['prompt' => 'A fox', 'images' => []]]);
        $job = OrchestratorJob::query()->where('unique_key', $interrupted['jobId'])->sole();
        $this->runner()->runOne($job->id);
        $this->runner()->runOne($job->id);
        $this->assertSame(['phase' => 'run', 'provider' => ['phase' => 'submit', 'images' => 0]], $job->refresh()->state);
        $this->assertSame(1, Credit::query()->count());
        OrchestratorJob::query()->whereKey($job->id)->update([
            'status' => OrchestratorJob::RUNNING, 'attempts' => 1, 'lease_id' => (string) Str::uuid(), 'leased_until' => now()->subSecond(),
        ]);
        $this->assertSame('failed', $this->runner()->runOne($job->id)['outcome']);
        Http::assertSentCount(2); // the first generation only
        $this->assertSame(0, Credit::query()->count());

        Credit::query()->create(['organization_id' => $this->organization->id, 'credits' => 1, 'type' => 'ai_videos']);
        try {
            $videos->start($this->organization, ['type' => 'seedance', 'output' => 'vertical', 'customParams' => ['prompt' => 'A fox', 'images' => []]]);
            $this->fail('No credit is left.');
        } catch (VideoFailed $exception) {
            $this->assertSame(402, $exception->getCode());
        }
    }

    public function test_image_text_slides_make_one_slide_per_step_and_render_once(): void
    {
        config(['postiz.elevenlabs_api_key' => 'eleven-secret', 'postiz.fal_key' => 'fal-secret']);
        $this->app->instance(SafeUrl::class, $this->resolver(['cdn.fal.test' => ['93.184.216.40']]));
        $this->fakeServices([
            'https://api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode(['slides' => [
                ['imagePrompt' => 'A dawn', 'voiceText' => 'First slide'], ['imagePrompt' => 'A dusk', 'voiceText' => 'Second slide'],
            ]])]]]]),
            'https://fal.run/fal-ai/ideogram/v2' => Http::response(['images' => [['url' => 'https://cdn.fal.test/image.jpg']]]),
            'https://cdn.fal.test/*' => fn () => Http::response("\xff\xd8\xff\xe0\x00\x10JFIF\x00".str_repeat("\0", 50)),
            // two seconds of a constant 128 kbps mp3
            'https://api.elevenlabs.io/v1/text-to-speech/*' => fn () => Http::response(str_repeat("\xff", 32000)),
        ]);
        $this->status = fn (string $id) => ['status' => 'COMPLETED', 'output' => ['type' => 'slideshow', 'status' => 'completed', 'output' => ['bytes' => 99]]];
        $videos = app(VideoGeneration::class);
        $start = $videos->start($this->organization, ['type' => 'image-text-slides', 'output' => 'vertical', 'customParams' => ['voice' => 'voice-1', 'prompt' => 'Sunrise to sunset']]);
        $job = OrchestratorJob::query()->where('unique_key', $start['jobId'])->sole();
        $this->status = function (string $id) use ($job) {
            $this->objects['video-'.$job->id.'-output.mp4'] = $this->mp4();

            return ['status' => 'COMPLETED', 'output' => ['type' => 'slideshow', 'status' => 'completed', 'output' => ['bytes' => 99]]];
        };

        $this->drive(8);

        $this->assertSame('completed', $videos->status($this->organization, $start['jobId'])['status']);
        $this->assertCount(1, $this->submitted);
        $slideshow = $this->submitted[0]['input'];
        $this->assertSame(['slideshow', ['width' => 1080, 'height' => 1920]], [$slideshow['type'], $slideshow['frame']]);
        $this->assertCount(2, $slideshow['slides']);
        $this->assertEqualsWithDelta([0, 2.5, 'First slide'], array_values($slideshow['subtitles']['cues'][0]), 0.001);
        $this->assertEqualsWithDelta([2.5, 5.5, 'Second slide'], array_values($slideshow['subtitles']['cues'][1]), 0.001);
        $this->assertTrue(Storage::disk('local')->exists(Media::query()->findOrFail($job->id)->disk_path));
        $this->assertSame([], $this->objects, 'The slides and the render are removed from the bucket.');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'elevenlabs') && $request->hasHeader('xi-api-key', 'eleven-secret'));
    }

    public function test_a_clipping_renders_each_clip_on_its_own_and_drafts_the_ones_that_made_it(): void
    {
        $channel = SocialConnection::create(['organization_id' => $this->organization->id, 'provider' => 'bluesky', 'account_id' => 'did:plc:clips', 'handle' => 'clips.bsky.social', 'app_password' => 'secret-pass']);
        $this->fakeServices(['https://api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode(['clips' => [
            ['from' => 0, 'to' => 1, 'title' => 'Opening', 'content' => 'Watch the opening'],
            ['from' => 2, 'to' => 3, 'title' => 'Ending', 'content' => 'Watch the ending'],
            ['from' => 1, 'to' => 2, 'title' => 'Overlap', 'content' => 'Overlaps both'],
        ]])]]]])]);
        $start = app(ClippingService::class)->start($this->organization, ['url' => 'https://www.youtube.com/watch?v=abc', 'clips' => 3, 'integrations' => [$channel->id]]);
        $clipping = ClippingRecord::query()->findOrFail($start['id']);
        $failing = null;
        $this->status = function (string $id) use ($clipping, &$failing) {
            [$type, $reference] = explode('|', $id);
            if ($type === 'ingest' && $reference === $clipping->id) {
                $this->objects['clipping-'.$clipping->id.'-transcript.json'] = json_encode($this->transcript());

                return ['status' => 'COMPLETED', 'output' => ['status' => 'completed', 'source' => ['title' => 'Talk', 'duration_seconds' => 600], 'transcript' => ['origin' => 'auto_generated']]];
            }
            $failing ??= $reference;
            if ($reference === $failing) {
                return ['status' => 'COMPLETED', 'output' => ['status' => 'failed', 'failure' => ['code' => 'SOURCE_UNAVAILABLE', 'message' => 'private', 'retryable' => false]]];
            }
            if ($type === 'ingest') {
                return ['status' => 'COMPLETED', 'output' => ['status' => 'completed', 'video' => ['bytes' => 10], 'source' => ['trim' => ['start_seconds' => 8]]]];
            }
            $this->objects['clip-'.$reference.'.mp4'] = $this->mp4();

            return ['status' => 'COMPLETED', 'output' => ['status' => 'completed', 'clips' => [['reference' => $reference, 'status' => 'completed', 'output' => ['bytes' => 99]]]]];
        };

        $this->drive(12);

        $clipping->refresh()->load('clips');
        $this->assertSame(['completed', null, 'Talk', 600], [$clipping->status, $clipping->error, $clipping->title, $clipping->duration]);
        $this->assertCount(2, $clipping->clips, 'Overlapping picks are dropped.');
        $this->assertSame(2, OrchestratorJob::query()->where('type', ClippingClip::TYPE)->where('status', OrchestratorJob::COMPLETED)->count());
        $failed = $clipping->clips->firstWhere('id', $failing);
        $rendered = $clipping->clips->firstWhere('status', 'completed');
        $this->assertSame(['failed', 'This video is private, removed, or restricted by age or region, so it cannot be clipped.'], [$failed->status, $failed->error]);
        $media = Media::query()->findOrFail($rendered->media_id);
        $this->assertSame(['video/mp4', $rendered->title.'.mp4'], [$media->mime_type, $media->original_name]);
        $this->assertSame(10, (int) Credit::query()->whereKey($clipping->id)->value('credits'), 'Ten minutes are charged under the clipping id.');

        $render = collect($this->submitted)->firstWhere('input.type', 'clip')['input'];
        $this->assertSame(['width' => 1080, 'height' => 1920, 'fit' => 'blur'], $render['frame']);
        $this->assertEqualsWithDelta($rendered->start - 8, $render['clips'][0]['start_seconds'], 0.001);
        $draft = Post::query()->where('organization_id', $this->organization->id)->sole();
        $this->assertSame([$channel->id, 'DRAFT', $rendered->content], [$draft->social_connection_id, $draft->state, $draft->content]);
        $this->assertSame([$media->id], $draft->attachments()->pluck('media.id')->all());
        $this->assertSame([], array_keys(array_filter($this->objects, fn ($body, $key) => ! str_starts_with($key, 'clip-'.$failing), ARRAY_FILTER_USE_BOTH)), 'Intermediate files are removed.');
        Http::assertNotSent(fn (Request $request) => str_contains(json_encode($request->data()), 'runpod-secret-key'));
    }

    public function test_a_clipping_that_rendered_nothing_is_refunded(): void
    {
        $this->fakeServices(['https://api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => json_encode(['clips' => [
            ['from' => 0, 'to' => 1, 'title' => 'Opening', 'content' => 'Watch'],
        ]])]]]])]);
        $start = app(ClippingService::class)->start($this->organization, ['url' => 'https://youtu.be/abc']);
        $this->status = function (string $id) use ($start) {
            [$type, $reference] = explode('|', $id);
            if ($reference === $start['id']) {
                $this->objects['clipping-'.$start['id'].'-transcript.json'] = json_encode($this->transcript());

                return ['status' => 'COMPLETED', 'output' => ['status' => 'completed', 'source' => ['duration_seconds' => 125], 'transcript' => ['origin' => 'auto_generated']]];
            }

            return ['status' => 'COMPLETED', 'output' => ['status' => 'failed', 'failure' => ['code' => 'BOOM', 'message' => 'https://r2.example.test/secret', 'retryable' => false]]];
        };

        $this->drive(10);

        $clipping = ClippingRecord::query()->with('clips')->findOrFail($start['id']);
        $this->assertSame(['failed', 'No clip could be rendered', null], [$clipping->status, $clipping->error, $clipping->credits_id]);
        $this->assertSame('The video could not be processed (BOOM).', $clipping->clips->first()->error);
        $this->assertSame(0, Credit::query()->count(), 'The three minutes are given back.');
    }

    public function test_only_retry_answers_resubmit_and_three_submits_end_the_clipping(): void
    {
        $this->fakeServices();
        $start = app(ClippingService::class)->start($this->organization, ['url' => 'https://www.youtube.com/watch?v=retry']);
        // A RunPod-level failure is a crashed job: the workflow submits it again.
        $this->status = fn (string $id) => ['status' => 'FAILED', 'error' => 'worker crashed'];

        $this->drive(10);

        $this->assertCount(3, $this->submitted);
        $this->assertSame(['status' => 'failed', 'error' => 'The video could not be analysed'], ClippingRecord::query()->findOrFail($start['id'])->only('status', 'error'));
        $this->assertSame(0, Credit::query()->count());
        $this->assertSame(OrchestratorJob::COMPLETED, OrchestratorJob::query()->where('unique_key', 'clipping_'.$start['id'])->value('status'));
    }

    public function test_a_stop_is_shown_to_the_customer_and_a_cancelled_clipping_is_closed_by_the_sweep(): void
    {
        $this->fakeServices();
        $long = app(ClippingService::class)->start($this->organization, ['url' => 'https://www.youtube.com/watch?v=long']);
        $this->status = fn (string $id) => ['status' => 'COMPLETED', 'output' => ['status' => 'failed', 'source' => ['duration_seconds' => 12000], 'failure' => ['code' => 'DURATION_TOO_LONG', 'retryable' => false]]];
        $this->drive(3);
        $this->assertSame('This video is 200 minutes long. It has to fit the clipping minutes left on this account for this month, and 180 minutes at most.', ClippingRecord::query()->findOrFail($long['id'])->error);

        $cancelled = app(ClippingService::class)->start($this->organization, ['url' => 'https://www.youtube.com/watch?v=cancel']);
        app(\App\Services\Media\Credits::class)->charge($cancelled['id'], $this->organization->id, 'clipping_minutes', 4);
        $this->assertTrue(Workflows::cancel('clipping_'.$cancelled['id']));
        $this->travel(6)->minutes();
        $this->assertSame(1, app(ClippingService::class)->closeAbandoned());
        $this->assertSame(['failed', 'The clipping never finished'], array_values(ClippingRecord::query()->findOrFail($cancelled['id'])->only('status', 'error')));
        $this->assertSame(0, Credit::query()->count());
    }

    public function test_a_clip_job_that_fails_for_good_is_recorded_on_its_clip_only(): void
    {
        $this->fakeServices(['https://api.runpod.ai/v2/ingest/run' => Http::response('down', 503)]);
        $clipping = ClippingRecord::query()->create(['organization_id' => $this->organization->id, 'url' => 'https://youtu.be/x', 'integrations' => [], 'status' => 'rendering', 'duration' => 100]);
        $clips = collect([[0, 20], [30, 50]])->map(fn (array $range) => ClipRecord::query()->create(['clipping_id' => $clipping->id, 'title' => 'T', 'content' => 'C', 'start' => $range[0], 'end' => $range[1]]));
        $job = Workflows::startOnce(ClippingClip::TYPE, ['clip_id' => $clips[0]->id, 'organization_id' => $this->organization->id], 'clipping_clip_'.$clips[0]->id);

        $this->drive(4);

        $this->assertSame(OrchestratorJob::FAILED, $job->refresh()->status);
        $this->assertSame(['failed', 'The clip could not be rendered'], array_values($clips[0]->refresh()->only('status', 'error')));
        $this->assertSame('pending', $clips[1]->refresh()->status);
        $this->assertSame('rendering', $clipping->refresh()->status);
    }

    private function upload(): Media
    {
        $path = 'social-media/'.$this->organization->id.'/'.Str::random(12).'.png';
        Storage::disk('local')->put($path, base64_decode(self::PNG));

        return Media::create([
            'organization_id' => $this->organization->id, 'disk_path' => $path, 'original_name' => 'pilot.png',
            'mime_type' => 'image/png', 'width' => 1, 'height' => 1, 'status' => 'processing',
        ]);
    }

    private function fakeServices(array $extra = []): void
    {
        Http::fake($extra + [
            self::R2.'*' => function (Request $request) {
                $key = rawurldecode(substr(parse_url($request->url(), PHP_URL_PATH), strlen('/media/')));
                $this->assertStringContainsString('X-Amz-Signature=', $request->url());
                $this->assertStringNotContainsString('r2-secret-value', $request->url());

                return match ($request->method()) {
                    'PUT' => (function () use ($key, $request) {
                        $this->objects[$key] = $request->body();

                        return Http::response('', 200);
                    })(),
                    'DELETE' => (function () use ($key) {
                        unset($this->objects[$key]);

                        return Http::response('', 204);
                    })(),
                    default => isset($this->objects[$key]) ? Http::response($this->objects[$key], 200) : Http::response('missing', 404),
                };
            },
            'https://api.runpod.ai/v2/*' => function (Request $request) {
                $path = parse_url($request->url(), PHP_URL_PATH);
                if (str_ends_with($path, '/run')) {
                    $this->submitted[] = ['endpoint' => explode('/', $path)[2], 'input' => $request['input']];

                    return Http::response(['id' => $request['input']['type'].'|'.$request['input']['reference'].'|'.count($this->submitted), 'status' => 'IN_QUEUE']);
                }

                return Http::response(($this->status)(rawurldecode(basename($path))));
            },
        ]);
    }

    private function transcript(): array
    {
        $segments = [[0, 15, 'Hello there.'], [15, 30, 'This is the point.'], [30, 45, 'Another idea.'], [45, 62, 'Goodbye now.']];

        return [
            'version' => 1, 'language' => 'en', 'origin' => 'auto_generated', 'word_level' => true,
            'segments' => array_map(fn (array $p) => ['start' => $p[0], 'end' => $p[1], 'text' => $p[2]], $segments),
            'words' => array_map(fn (array $p) => ['text' => $p[2], 'start' => $p[0], 'end' => $p[1]], $segments),
        ];
    }

    private function mp4(): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\0", 64);
    }

    private function drive(int $minutes): void
    {
        for ($i = 0; $i < $minutes; $i++) {
            $this->runner()->run(50, 60);
            $this->travel(1)->minutes();
        }
    }

    private function runner(): Runner
    {
        return app(Runner::class);
    }

    private function resolver(array $hosts): SafeUrl
    {
        return new class($hosts) extends SafeUrl
        {
            public function __construct(private array $hosts) {}

            protected function lookup(string $host): array
            {
                return $this->hosts[$host] ?? [];
            }
        };
    }
}

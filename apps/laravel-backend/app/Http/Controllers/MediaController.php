<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\Post;
use App\Orchestration\Workflows;
use App\Services\Media\Credits;
use App\Services\Media\MediaContent;
use App\Services\Media\MediaProcessing;
use App\Services\Media\Videos\VideoFailed;
use App\Services\Media\Videos\VideoGeneration;
use App\Services\Media\Videos\VideoProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class MediaController
{
    public function dashboardUpload(Request $request, MediaProcessing $processing): Response
    {
        abort_unless(config('postiz.legacy_dashboard_uploads'), 410, 'Upload through Google Drive from the Media Library.');

        return $this->upload($request, $processing);
    }

    public function upload(Request $request, MediaProcessing $processing): Response
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimetypes:image/jpeg,image/png,video/mp4', 'max:51200']]);
        $file = $data['file'];
        $mime = $file->getMimeType();
        $isVideo = $mime === 'video/mp4';
        $dimensions = [0, 0];
        if (! $isVideo) {
            $request->validate(['file' => ['image', 'max:976']]);
            $dimensions = getimagesize($file->getPathname());
            abort_unless($dimensions && $dimensions[0] <= 6000 && $dimensions[1] <= 6000, 422, 'Invalid image dimensions.');
            $mime = $dimensions['mime'];
        }

        $organization = $request->attributes->get('organization')->id;
        $directory = 'social-media/'.$organization;
        $path = $isVideo ? $file->storeAs($directory, pathinfo($file->hashName(), PATHINFO_FILENAME).'.mp4', 'local') : $file->store($directory, 'local');
        abort_unless($path, 503, 'Could not store the media file.');

        try {
            $media = Media::create([
                'organization_id' => $organization, 'disk_path' => $path,
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'mime_type' => $mime,
                'width' => $dimensions[0], 'height' => $dimensions[1],
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }

        // Only with the media service configured: the orchestrator normalizes
        // the file and the status flips back to ready (or failed) on its own.
        if ($processing->shouldProcess($media)) {
            try {
                DB::transaction(function () use ($media, $organization): void {
                    $media->update(['status' => 'processing']);
                    Workflows::emit(Workflows::MEDIA_UPLOADED, ['media_id' => $media->id, 'organization_id' => $organization]);
                });
            } catch (\Throwable $exception) {
                // no event means nothing would ever flip the status
                Log::warning('Media processing could not be started', ['media_id' => $media->id, 'error' => $exception->getMessage()]);
                $media->refresh();
            }
        }

        return response()->json($media->forEditor($request), 201);
    }

    public function index(Request $request): Response
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:0', 'max:100000'], 'search' => ['nullable', 'string', 'max:255']]);
        $query = $this->records($request);
        if (! empty($data['search'])) {
            $query->whereLike('original_name', '%'.$data['search'].'%');
        }
        $count = $query->count();
        $results = $query->orderByDesc('created_at')->orderByDesc('id')->offset(($data['page'] ?? 0) * 18)->limit(18)->get();

        return response()->json(['pages' => (int) ceil($count / 18), 'results' => $results->map(fn (Media $item) => $item->forEditor($request))]);
    }

    public function file(Request $request, string $id): Response
    {
        $media = $this->records($request)->findOrFail($id);
        if ($media->drive_file_id) {
            return app(MediaContent::class)->response($media, $request->header('Range'));
        }
        if (str_starts_with($media->disk_path, 'r2/')) {
            $bucketUrl = rtrim((string) config('postiz.cloudflare_bucket_url'), '/');
            abort_if($bucketUrl === '', 404);

            return redirect()->away($bucketUrl.'/'.basename($media->disk_path));
        }

        $disk = Storage::disk('local');
        abort_unless($disk->exists($media->disk_path), 404);

        $headers = [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        return $media->isVideo()
            ? response()->file($disk->path($media->disk_path), $headers)
            : $disk->response($media->disk_path, basename($media->disk_path), $headers);
    }

    public function createUploadSession(Request $request): Response
    {
        $organization = $request->attributes->get('organization')->id;
        $sessionId = (string) Str::uuid();
        $ticket = Str::random(40);
        Cache::put('uploadSession:'.$sessionId, $organization, now()->addHour());
        Cache::put('uploadTicket:'.$ticket, ['org' => $organization, 'sessionId' => $sessionId], now()->addHour());
        Cache::put('uploadSessionMedia:'.$sessionId, [], now()->addHour());

        return response()->json(['ticket' => $ticket, 'sessionId' => $sessionId], 201);
    }

    public function widgetUpload(Request $request, MediaProcessing $processing): Response
    {
        $ticket = $this->resolveWidgetTicket($request);
        $request->attributes->set('organization', (object) ['id' => $ticket['org']]);

        $response = $this->upload($request, $processing);
        $payload = json_decode((string) $response->getContent(), true);
        if (is_array($payload) && isset($payload['id'])) {
            $key = 'uploadSessionMedia:'.$ticket['sessionId'];
            $list = Cache::get($key, []);
            $list[] = $payload['id'];
            Cache::put($key, $list, now()->addHour());
        }

        return $response->header('Access-Control-Allow-Origin', '*');
    }

    public function widgetStatus(Request $request): Response
    {
        $ticket = $this->resolveWidgetTicket($request);
        $ids = Cache::get('uploadSessionMedia:'.$ticket['sessionId'], []);
        $items = Media::query()
            ->where('organization_id', $ticket['org'])
            ->whereIn('id', is_array($ids) ? $ids : [])
            ->get()
            ->map(fn (Media $media) => $media->forEditor($request))
            ->values()
            ->all();

        return response()->json($items)->header('Access-Control-Allow-Origin', '*');
    }

    private function resolveWidgetTicket(Request $request): array
    {
        $token = $request->query('ticket');
        $ticket = is_string($token) ? Cache::get('uploadTicket:'.$token) : null;
        if (! is_array($ticket) || empty($ticket['org']) || empty($ticket['sessionId'])) {
            abort(401, 'Upload ticket not found or expired');
        }
        if (Cache::get('uploadSession:'.$ticket['sessionId']) !== $ticket['org']) {
            abort(401, 'Upload session expired');
        }
        abort_unless(app(\App\Services\Billing\RazorpayBilling::class)->allows($ticket['org']), 402, 'This workspace needs an active Socialite plan.');

        return $ticket;
    }

    public function status(Request $request, string $id): Response
    {
        return response()->json($this->records($request)->findOrFail($id)->forEditor($request));
    }

    public function signedMedia(string $post, string $media): Response
    {
        $publication = Post::query()->whereKey($post)->firstOrFail();
        $item = $publication->attachments()->where('media.organization_id', $publication->organization_id)->findOrFail($media);
        if ($item->drive_file_id) {
            return app(MediaContent::class)->response($item, request()->header('Range'));
        }
        $disk = Storage::disk('local');
        abort_unless($disk->exists($item->disk_path), 404);

        $headers = [
            'Content-Type' => $item->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        return $item->isVideo()
            ? response()->file($disk->path($item->disk_path), $headers)
            : $disk->response($item->disk_path, basename($item->disk_path), $headers);
    }

    public function information(Request $request): Response
    {
        $data = $request->validate(['id' => ['required', 'uuid'], 'alt' => ['nullable', 'string', 'max:1000']]);
        $media = $this->records($request)->findOrFail($data['id']);
        $media->update(['alt' => $data['alt'] ?? null]);

        return response()->json($media->forEditor($request));
    }

    public function delete(Request $request, string $id): Response
    {
        $media = $this->records($request)->findOrFail($id);
        try {
            $media->delete();
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1451) {
                return response()->json(['message' => 'Remove the media from its posts before deleting it.'], 409);
            }

            throw $exception;
        }

        if (! $media->drive_file_id) {
            Storage::disk('local')->delete($media->disk_path);
        }

        return response()->json(['id' => $id]);
    }

    public function videoOptions(VideoGeneration $videos): Response
    {
        return response()->json(array_map(static fn (VideoProvider $provider) => [
            'identifier' => $provider->identifier(),
            'title' => $provider->title(),
            'trial' => $provider->trial(),
        ], $videos->providers()));
    }

    public function generateVideo(Request $request, VideoGeneration $videos): Response
    {
        $organization = $request->attributes->get('organization');
        try {
            return response()->json($videos->start($organization, $request->all()));
        } catch (VideoFailed $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->getCode() ?: 422);
        }
    }

    public function videoStatus(Request $request, string $jobId, VideoGeneration $videos): Response
    {
        return response()->json($videos->status($request->attributes->get('organization'), $jobId));
    }

    public function generateVideoAllowed(Request $request, string $type, VideoGeneration $videos, Credits $credits): Response
    {
        $organization = $request->attributes->get('organization');
        $provider = $videos->provider($type);
        if (! $provider) {
            return response()->json(['allowed' => false, 'reason' => 'Video provider is not available.']);
        }
        if (! $provider->trial() && $organization->is_trailing) {
            return response()->json(['allowed' => false, 'reason' => 'This video generator is not available in trial mode.']);
        }
        $balance = $credits->balance($organization->id, Credits::AI_VIDEOS);
        if ($balance !== null && $balance <= 0) {
            return response()->json(['allowed' => false, 'reason' => 'No AI video credits are left on this account.']);
        }

        return response()->json(['allowed' => true]);
    }

    public function videoFunction(Request $request, VideoGeneration $videos): Response
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:64'],
            'functionName' => ['required', 'string', 'max:64'],
            'params' => ['nullable', 'array'],
        ]);

        if ($data['functionName'] === 'status' && is_string($data['params']['jobId'] ?? null)) {
            return response()->json($videos->status($request->attributes->get('organization'), $data['params']['jobId']));
        }

        if ($data['identifier'] === 'image-text-slides' && $data['functionName'] === 'loadVoices') {
            $key = config('postiz.elevenlabs_api_key');
            abort_unless(filled($key), 503, 'Voice generation is not configured.');
            try {
                $response = Http::withHeaders(['xi-api-key' => $key, 'Accept' => 'application/json'])
                    ->connectTimeout(10)->timeout(30)
                    ->get('https://api.elevenlabs.io/v2/voices', ['page_size' => 40, 'category' => 'premade']);
            } catch (ConnectionException) {
                return response()->json(['message' => 'Could not reach ElevenLabs.'], 502);
            }
            abort_unless($response->successful(), 502, 'ElevenLabs rejected the voice list request.');
            $voices = array_map(static fn (array $voice) => [
                'id' => $voice['voice_id'] ?? '',
                'name' => $voice['name'] ?? '',
                'preview_url' => $voice['preview_url'] ?? null,
            ], $response->json('voices', []));

            return response()->json(['voices' => $voices]);
        }

        return response()->json(['message' => "Function {$data['functionName']} not found on video instance"], 400);
    }

    public function generateImage(Request $request, Credits $credits): Response
    {
        $data = $request->validate(['prompt' => ['required', 'string', 'max:4000']]);
        $base64 = $this->renderImage($request, $credits, $data['prompt'], enhancePrompt: false);

        return response()->json(['output' => 'data:image/png;base64,'.$base64]);
    }

    public function generateImageWithPrompt(Request $request, Credits $credits): Response
    {
        $data = $request->validate(['prompt' => ['required', 'string', 'max:4000']]);
        $base64 = $this->renderImage($request, $credits, $data['prompt'], enhancePrompt: true);
        $bytes = base64_decode($base64, true);
        abort_unless($bytes !== false && $bytes !== '', 502, 'Image generator returned invalid image bytes.');

        $organization = $request->attributes->get('organization')->id;
        $path = 'social-media/'.$organization.'/'.Str::uuid().'.png';
        abort_unless(Storage::disk('local')->put($path, $bytes), 503, 'Could not store generated image.');
        $size = @getimagesizefromstring($bytes) ?: [1024, 1024];

        $media = Media::create([
            'organization_id' => $organization,
            'disk_path' => $path,
            'original_name' => 'ai-generated-image.png',
            'mime_type' => 'image/png',
            'width' => $size[0],
            'height' => $size[1],
        ]);

        return response()->json($media->forEditor($request), 201);
    }

    public function saveMedia(Request $request): Response
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'originalName' => ['nullable', 'string', 'max:255'],
        ]);
        $bucketUrl = rtrim((string) config('postiz.cloudflare_bucket_url'), '/');
        abort_if($bucketUrl === '' || preg_match('/[\\\\\\/]/', $data['name']) || in_array($data['name'], ['.', '..'], true), 400, 'Invalid file name');

        $organization = $request->attributes->get('organization')->id;
        $media = Media::create([
            'organization_id' => $organization,
            'disk_path' => 'r2/'.$organization.'/'.$data['name'],
            'original_name' => mb_substr($data['originalName'] ?: $data['name'], 0, 255),
            'mime_type' => str_ends_with(strtolower($data['name']), '.mp4') ? 'video/mp4' : 'image/png',
            'width' => 0,
            'height' => 0,
        ]);

        return response()->json($media->forEditor($request), 201);
    }

    private function renderImage(Request $request, Credits $credits, string $prompt, bool $enhancePrompt): string
    {
        $key = config('postiz.openai_api_key');
        abort_unless(filled($key), 503, 'OpenAI is not configured.');
        $organization = $request->attributes->get('organization')->id;
        $balance = $credits->balance($organization, Credits::AI_IMAGES);
        abort_if($balance !== null && $balance <= 0, 402, 'No AI image credits are left on this account.');

        $finalPrompt = $prompt;
        if ($enhancePrompt) {
            try {
                $rewrite = Http::withToken($key)->acceptJson()->asJson()->connectTimeout(10)->timeout(60)
                    ->post('https://api.openai.com/v1/chat/completions', [
                        'model' => config('postiz.openai_model', 'gpt-6.2-sol'),
                        'messages' => [
                            ['role' => 'system', 'content' => 'Create a concise, vivid image generation prompt for the social media post below. Return only the prompt text.'],
                            ['role' => 'user', 'content' => $prompt],
                        ],
                    ]);
                if ($rewrite->successful() && is_string($rewrite->json('choices.0.message.content'))) {
                    $finalPrompt = trim($rewrite->json('choices.0.message.content'));
                }
            } catch (ConnectionException) {
                // Fall back to the user prompt when prompt enhancement is unavailable.
            }
        }

        try {
            $response = Http::withToken($key)->acceptJson()->asJson()->connectTimeout(10)->timeout(120)
                ->post('https://api.openai.com/v1/images/generations', [
                    'model' => 'dall-e-3',
                    'prompt' => $finalPrompt,
                    'n' => 1,
                    'size' => '1024x1024',
                    'response_format' => 'b64_json',
                ]);
        } catch (ConnectionException) {
            abort(502, 'Could not reach OpenAI image generation.');
        }

        abort_unless($response->successful(), 502, 'OpenAI rejected the image generation request.');
        $base64 = $response->json('data.0.b64_json');
        abort_unless(is_string($base64) && $base64 !== '', 502, 'OpenAI did not return image bytes.');
        $credits->charge((string) Str::uuid(), $organization, Credits::AI_IMAGES, 1);

        return $base64;
    }

    private function records(Request $request): Builder
    {
        return Media::query()->where('organization_id', $request->attributes->get('organization')->id);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\ThirdParty;
use App\Orchestration\SafeUrl;
use App\Policies\MembershipPolicy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ThirdPartyController
{
    public function __construct(private SafeUrl $safeUrl) {}

    public function catalog(): JsonResponse
    {
        return response()->json($this->definitions());
    }

    public function index(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $byIdentifier = collect($this->definitions())->keyBy('identifier');
        $items = ThirdParty::query()->where('organization_id', $organization)->orderBy('created_at')->get();

        return response()->json($items->map(function (ThirdParty $item) use ($byIdentifier): array {
            $meta = $byIdentifier->get($item->identifier, []);

            return [
                'id' => $item->id,
                'organizationId' => $item->organization_id,
                'identifier' => $item->identifier,
                'name' => $item->name,
                'internalId' => $item->internal_id,
                'title' => $meta['title'] ?? ucfirst($item->identifier),
                'position' => $meta['position'] ?? 'media',
                'fields' => $meta['fields'] ?? [],
                'description' => $meta['description'] ?? '',
            ];
        })->values()->all());
    }

    public function store(Request $request, string $identifier): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $meta = collect($this->definitions())->firstWhere('identifier', $identifier);
        abort_unless($meta !== null && $identifier !== 'hubspot', 400, 'Invalid identifier');

        $data = $request->validate(['api' => ['required', 'string', 'max:512']]);
        $account = $this->verifyProvider($identifier, $data['api']);
        abort_unless($account !== null, 400, 'Invalid API key');

        $organization = $request->attributes->get('organization')->id;
        $exists = ThirdParty::query()->where('organization_id', $organization)
            ->where('internal_id', $account['id'])->exists();
        abort_if($exists, 400, 'Integration Already Exists');

        $record = ThirdParty::query()->create([
            'organization_id' => $organization,
            'identifier' => $identifier,
            'name' => $account['name'],
            'internal_id' => $account['id'],
            'api_key' => $data['api'],
        ]);

        return response()->json(['id' => $record->id]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $record = ThirdParty::query()->where('organization_id', $organization)->findOrFail($id);
        $record->delete();

        return response()->json(['id' => $record->id]);
    }

    public function callFunction(Request $request, string $id, string $functionName): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $record = ThirdParty::query()->where('organization_id', $organization)->findOrFail($id);
        $apiKey = (string) $record->api_key;
        $payload = $request->all();

        try {
            $result = match ($record->identifier.':'.$functionName) {
                'heygen:voices' => $this->heygenVoices($apiKey),
                'heygen:avatars' => $this->heygenAvatars($apiKey),
                'reelfarm:listMedia' => $this->reelfarmMedia($apiKey, (int) ($payload['page'] ?? 1)),
                default => abort(400, 'Unsupported third-party function'),
            };
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not reach third-party provider.'], 502);
        }

        return response()->json($result);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $record = ThirdParty::query()->where('organization_id', $organization)->findOrFail($id);
        abort_unless($record->identifier === 'heygen', 400, 'Provider does not support video generation');

        $data = $request->validate([
            'avatar' => ['required', 'string', 'max:255'],
            'voice' => ['required', 'string', 'max:255'],
            'text' => ['required', 'string', 'max:5000'],
            'aspect_ratio' => ['nullable', 'in:16:9,9:16,1:1'],
            'captions' => ['nullable', 'boolean'],
        ]);

        $response = Http::withHeaders(['x-api-key' => (string) $record->api_key, 'Accept' => 'application/json'])
            ->connectTimeout(10)->timeout(60)
            ->post('https://api.heygen.com/v2/video/generate', [
                'video_inputs' => [[
                    'character' => ['type' => 'avatar', 'avatar_id' => $data['avatar']],
                    'voice' => ['type' => 'text', 'input_text' => $data['text'], 'voice_id' => $data['voice']],
                ]],
                'dimension' => match ($data['aspect_ratio'] ?? '9:16') {
                    '16:9' => ['width' => 1280, 'height' => 720],
                    '1:1' => ['width' => 1080, 'height' => 1080],
                    default => ['width' => 720, 'height' => 1280],
                },
                'caption' => (bool) ($data['captions'] ?? false),
            ]);

        abort_unless($response->successful() && is_string($response->json('data.video_id')), 502, 'HeyGen rejected the generation request.');

        return response()->json(['videoId' => $response->json('data.video_id')]);
    }

    public function importMedia(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $record = ThirdParty::query()->where('organization_id', $organization)->findOrFail($id);
        abort_unless($record->identifier === 'reelfarm', 400, 'Import not supported');

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:10'],
            'items.*.url' => ['required', 'string', 'max:2048'],
            'items.*.name' => ['nullable', 'string', 'max:255'],
        ]);

        $imported = [];
        foreach ($data['items'] as $item) {
            $target = $this->safeUrl->resolve($item['url'], httpsOnly: true);
            abort_unless($target !== null, 422, 'Media URL must be a public HTTPS URL.');
            try {
                $response = $this->safeUrl->client($target)->timeout(60)
                    ->withOptions(['curl' => $this->safeUrl->sizeLimit(50 * 1024 * 1024)])
                    ->get($target['url']);
            } catch (ConnectionException) {
                abort(502, 'Could not download media from third-party source.');
            }
            abort_unless($response->successful(), 502, 'Third-party media download failed.');

            $bytes = $response->body();
            $mime = str_starts_with(strtolower((string) $response->header('Content-Type')), 'video/') ? 'video/mp4' : 'image/png';
            $ext = $mime === 'video/mp4' ? '.mp4' : '.png';
            $path = 'social-media/'.$organization.'/'.Str::uuid().$ext;
            abort_unless(Storage::disk('local')->put($path, $bytes), 503, 'Could not store imported media.');

            $media = Media::create([
                'organization_id' => $organization,
                'disk_path' => $path,
                'original_name' => mb_substr($item['name'] ?: ('reelfarm-import'.$ext), 0, 255),
                'mime_type' => $mime,
                'width' => 0,
                'height' => 0,
            ]);
            $imported[] = $media->forEditor($request);
        }

        return response()->json($imported);
    }

    /** @return list<array> */
    private function definitions(): array
    {
        return array_values(array_filter([
            [
                'identifier' => 'heygen',
                'title' => 'HeyGen',
                'description' => 'HeyGen is a platform for creating AI-generated avatars videos.',
                'position' => 'media',
                'fields' => [],
            ],
            [
                'identifier' => 'reelfarm',
                'title' => 'Reel.Farm',
                'description' => 'Import UGC and greenscreen videos from your Reel.Farm account.',
                'position' => 'media-library',
                'fields' => [],
            ],
            env('HUBSPOT_INSTALL_URL') ? [
                'identifier' => 'hubspot',
                'title' => 'HubSpot',
                'description' => 'Schedule and manage your posts from HubSpot agents in Agent Builder.',
                'position' => 'media',
                'fields' => [],
                'installUrl' => env('HUBSPOT_INSTALL_URL'),
            ] : null,
        ]));
    }

    /** @return array{name: string, username: string, id: string}|null */
    private function verifyProvider(string $identifier, string $apiKey): ?array
    {
        try {
            if ($identifier === 'heygen') {
                $res = Http::withHeaders(['accept' => 'application/json', 'x-api-key' => $apiKey])
                    ->connectTimeout(5)->timeout(15)->get('https://api.heygen.com/v1/user/me');
                if (! $res->successful()) {
                    return null;
                }
                $data = $res->json('data', []);
                $username = (string) ($data['username'] ?? '');
                if ($username === '') {
                    return null;
                }

                return [
                    'name' => trim(($data['first_name'] ?? '').' '.($data['last_name'] ?? '')) ?: $username,
                    'username' => $username,
                    'id' => $username,
                ];
            }

            if ($identifier === 'reelfarm') {
                $res = Http::withToken($apiKey)->connectTimeout(5)->timeout(15)
                    ->get('https://reel.farm/api/v1/videos', ['limit' => 1]);
                if (! $res->successful()) {
                    return null;
                }

                return ['name' => 'Reel.Farm', 'username' => 'reelfarm', 'id' => substr($apiKey, -8)];
            }
        } catch (ConnectionException) {
            return null;
        }

        return null;
    }

    private function heygenVoices(string $apiKey): array
    {
        $res = Http::withHeaders(['accept' => 'application/json', 'x-api-key' => $apiKey])
            ->connectTimeout(5)->timeout(20)->get('https://api.heygen.com/v2/voices');
        abort_unless($res->successful(), 502, 'Could not fetch HeyGen voices.');

        return array_slice($res->json('data.voices', []), 0, 20);
    }

    private function heygenAvatars(string $apiKey): array
    {
        $res = Http::withHeaders(['accept' => 'application/json', 'x-api-key' => $apiKey])
            ->connectTimeout(5)->timeout(20)->get('https://api.heygen.com/v2/avatar_group.list', ['include_public' => 'false']);
        abort_unless($res->successful(), 502, 'Could not fetch HeyGen avatars.');

        return array_slice($res->json('data.avatar_group_list', []), 0, 20);
    }

    private function reelfarmMedia(string $apiKey, int $page): array
    {
        $limit = 20;
        $offset = max(0, ($page - 1) * $limit);
        $all = [];
        foreach (['ugc', 'greenscreen'] as $type) {
            $res = Http::withToken($apiKey)->connectTimeout(5)->timeout(20)
                ->get('https://reel.farm/api/v1/videos', ['video_type' => $type, 'status' => 'completed', 'limit' => $limit, 'offset' => $offset]);
            if ($res->successful()) {
                $videos = $res->json('videos') ?? $res->json('data') ?? [];
                foreach ($videos as $video) {
                    $all[] = [
                        'id' => $video['id'] ?? '',
                        'url' => $video['video_url'] ?? $video['url'] ?? '',
                        'thumbnail' => $video['thumbnail_url'] ?? $video['thumbnail'] ?? null,
                        'name' => $video['title'] ?? $video['name'] ?? 'Reel.Farm video',
                        'type' => 'video',
                    ];
                }
            }
        }

        return ['results' => $all, 'pages' => max(1, (int) ceil(count($all) / $limit))];
    }
}

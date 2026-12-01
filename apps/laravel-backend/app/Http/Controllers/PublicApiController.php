<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\Notification;
use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\SocialConnection;
use App\Models\User;
use App\Orchestration\SafeUrl;
use App\Services\Media\Credits;
use App\Services\Media\MediaProcessing;
use App\Social\DirectChannels;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PublicApiController
{
    public function uploadFromUrl(Request $request, SafeUrl $safeUrl, MediaProcessing $processing): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'url', 'max:2048'],
        ]);
        $target = $safeUrl->resolve($data['url'], httpsOnly: true);
        abort_unless($target !== null, 422, 'Media URL must be a public HTTPS URL.');

        try {
            $res = $safeUrl->client($target)->timeout(45)
                ->withOptions(['curl' => $safeUrl->sizeLimit(50 * 1024 * 1024)])
                ->get($target['url']);
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not download media from URL.'], 502);
        }
        abort_unless($res->successful(), 502, 'Media download failed.');

        $bytes = $res->body();
        $mime = strtolower(explode(';', (string) $res->header('Content-Type'))[0]);
        $ext = match ($mime) {
            'video/mp4' => '.mp4',
            'image/jpeg', 'image/jpg' => '.jpg',
            'image/webp' => '.webp',
            default => '.png',
        };
        if (! in_array($mime, ['video/mp4', 'image/jpeg', 'image/png', 'image/webp'], true)) {
            $mime = 'image/png';
        }
        $organization = $request->attributes->get('organization')->id;
        $path = 'social-media/'.$organization.'/'.Str::uuid().$ext;
        abort_unless(Storage::disk('local')->put($path, $bytes), 503, 'Could not store uploaded media.');

        $dims = $mime === 'video/mp4' ? [0, 0] : (@getimagesizefromstring($bytes) ?: [0, 0]);
        $media = Media::create([
            'organization_id' => $organization,
            'disk_path' => $path,
            'original_name' => basename((string) parse_url($data['url'], PHP_URL_PATH)) ?: ('upload'.$ext),
            'mime_type' => $mime,
            'width' => $dims[0],
            'height' => $dims[1],
        ]);

        return response()->json($media->forEditor($request), 201);
    }

    public function groups(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $groups = SocialConnection::query()
            ->where('organization_id', $organization)
            ->whereNotNull('group_name')
            ->distinct()
            ->pluck('group_name')
            ->values()
            ->all();

        return response()->json(['groups' => $groups]);
    }

    public function createConnectLink(Request $request, DirectChannels $directChannels): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:64'],
        ]);
        $channel = $directChannels->find($data['provider']);
        abort_unless($channel !== null && $channel->enabled(), 400, 'Provider unavailable');

        $token = Str::random(40);
        $organization = $request->attributes->get('organization');
        Cache::put('postiz:connect-link:'.$token, [
            'organization_id' => $organization->id,
            'user_id' => $request->attributes->get('oauth_user_id'),
            'provider' => $data['provider'],
        ], now()->addDay());

        $frontend = rtrim((string) config('postiz.frontend_url'), '/');

        return response()->json(['url' => $frontend.'/connect/'.$token, 'token' => $token], 201);
    }

    public function deleteIntegration(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $connection = SocialConnection::query()->where('organization_id', $organization)->findOrFail($id);
        $connection->delete();

        return response()->json(['id' => $id, 'deleted' => true]);
    }

    public function integrationSettings(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $connection = SocialConnection::query()->where('organization_id', $organization)->findOrFail($id);

        return response()->json([
            'id' => $connection->id,
            'identifier' => $connection->provider,
            'additionalSettings' => $connection->additional_settings ?? [],
            'postingTimes' => $connection->posting_times ?? [],
        ]);
    }

    public function integrationTrigger(Request $request, string $id, IntegrationController $integrations): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'data' => ['nullable', 'array'],
        ]);
        $request->merge(['id' => $id, 'name' => $data['name'], 'data' => $data['data'] ?? []]);

        return $integrations->providerFunction(
            $request,
            app(\App\Social\Pinterest::class),
            app(\App\Social\Whop::class),
            app(\App\Social\TikTokBusiness::class),
        );
    }

    public function notifications(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $items = Notification::query()->where('organization_id', $organization)
            ->orderByDesc('created_at')->limit(50)->get();

        return response()->json(['notifications' => $items]);
    }

    public function updatePostSettings(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $post = Post::query()->where('organization_id', $organization)->findOrFail($id);
        $data = $request->validate(['settings' => ['required', 'array']]);
        $post->update(['provider_settings' => $data['settings']]);

        return response()->json(['id' => $post->id, 'settings' => $post->provider_settings]);
    }

    public function updatePostAttachments(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $post = Post::query()->where('organization_id', $organization)->findOrFail($id);
        $data = $request->validate([
            'attachments' => ['required', 'array', 'max:20'],
            'attachments.*' => ['required', 'uuid'],
        ]);
        $valid = Media::query()->where('organization_id', $organization)->whereKey($data['attachments'])->pluck('id')->all();
        abort_unless(count($valid) === count($data['attachments']), 422, 'Media must belong to this organization.');

        $sync = [];
        foreach (array_values($data['attachments']) as $pos => $mediaId) {
            $sync[$mediaId] = ['position' => $pos];
        }
        $post->attachments()->sync($sync);

        return response()->json(['id' => $post->id, 'attachments' => $data['attachments']]);
    }

    public function updatePostStatus(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $post = Post::query()->where('organization_id', $organization)->findOrFail($id);
        $data = $request->validate(['state' => ['required', 'in:DRAFT,QUEUE,PUBLISHED,ERROR,CANCELED']]);
        $post->update(['state' => $data['state']]);

        return response()->json(['id' => $post->id, 'state' => $post->state]);
    }

    public function users(Request $request): JsonResponse
    {
        $this->assertSuperAdminRequest($request);
        $q = trim((string) $request->query('name', ''));
        $users = User::query()
            ->when($q !== '', static fn ($query) => $query->whereLike('email', '%'.$q.'%')->orWhereLike('name', '%'.$q.'%'))
            ->limit(25)
            ->get(['id', 'email', 'name', 'is_super_admin']);

        return response()->json($users);
    }

    public function debugPost(Request $request, string $id): JsonResponse
    {
        $this->assertSuperAdminRequest($request);
        $organization = $request->attributes->get('organization')->id;
        $post = Post::query()->where('organization_id', $organization)->with(['connection', 'attachments', 'tags'])->findOrFail($id);

        return response()->json([
            'id' => $post->id,
            'group' => $post->group_key,
            'state' => $post->state,
            'publishDate' => $post->publish_date?->toISOString(),
            'lastError' => $post->last_error,
            'releaseId' => $post->release_id,
            'provider' => $post->connection?->provider,
        ]);
    }

    public function debugAccount(Request $request): JsonResponse
    {
        $this->assertSuperAdminRequest($request);
        $org = $request->attributes->get('organization');

        return response()->json([
            'id' => $org->id,
            'name' => $org->name,
            'channelsCount' => SocialConnection::query()->where('organization_id', $org->id)->count(),
            'postsCount' => Post::query()->where('organization_id', $org->id)->count(),
        ]);
    }

    public function debugChannels(Request $request): JsonResponse
    {
        $this->assertSuperAdminRequest($request);
        $org = $request->attributes->get('organization');

        return response()->json(
            SocialConnection::query()->where('organization_id', $org->id)->get(['id', 'provider', 'account_id', 'handle', 'disabled', 'refresh_needed'])
        );
    }

    public function debugActivity(Request $request): JsonResponse
    {
        $this->assertSuperAdminRequest($request);
        $org = $request->attributes->get('organization');

        return response()->json(
            OrchestratorJob::query()->where('organization_id', $org->id)->orderByDesc('created_at')->limit(50)->get()
        );
    }

    public function resetCredits(Request $request, Credits $credits): JsonResponse
    {
        $this->assertSuperAdminRequest($request);
        $data = $request->validate([
            'type' => ['required', 'in:ai_images,ai_videos,clipping_minutes'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
        $organization = $request->attributes->get('organization')->id;
        $credits->charge((string) Str::uuid(), $organization, $data['type'], -(int) $data['amount']);

        return response()->json(['balance' => $credits->balance($organization, $data['type'])]);
    }

    public function publicPostPreview(string $id): JsonResponse
    {
        $post = Post::query()->with(['connection', 'attachments'])->find($id)
            ?? Post::query()->with(['connection', 'attachments'])->where('group_key', $id)->firstOrFail();

        return response()->json([
            'id' => $post->id,
            'group' => $post->group_key,
            'content' => $post->content,
            'publishDate' => $post->publish_date?->toISOString(),
            'provider' => $post->connection?->provider,
            'handle' => $post->connection?->handle,
        ]);
    }

    public function publicPostComments(string $id): JsonResponse
    {
        $comments = PostComment::query()->where('post_id', $id)->with('user:id,name,email')->orderBy('created_at')->get();

        return response()->json($comments->map(static fn (PostComment $c) => [
            'id' => $c->id,
            'content' => $c->content,
            'resolved' => $c->resolved,
            'createdAt' => $c->created_at?->toISOString(),
            'user' => ['id' => $c->user?->id, 'name' => $c->user?->name],
        ])->values()->all());
    }

    private function assertSuperAdminRequest(Request $request): void
    {
        $userId = $request->attributes->get('oauth_user_id');
        if ($userId && User::query()->whereKey($userId)->where('is_super_admin', true)->exists()) {
            return;
        }
        $secret = (string) config('app.key');
        $header = (string) $request->header('x-super-admin-token');
        abort_unless($secret !== '' && $header !== '' && hash_equals(hash('sha256', $secret), $header), 403, 'Unauthorized');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\GoogleWorkspaceAccount;
use App\Models\Media;
use App\Services\Media\GoogleDriveMedia;
use App\Social\PublishException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DriveMediaController
{
    public function accounts(Request $request): JsonResponse
    {
        return response()->json(['accounts' => $this->ownAccounts($request)->latest()->get(['id', 'email'])]);
    }

    public function start(Request $request, GoogleDriveMedia $drive): JsonResponse
    {
        abort_unless($request->isJson(), 415, 'Use JSON upload metadata only.');
        $file = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'mimeType' => ['required', Rule::in(GoogleDriveMedia::TYPES)],
            'size' => ['required', 'integer', 'min:1', 'max:1073741824'],
            'accountId' => ['nullable', 'uuid'],
        ]);
        abort_if($file['mimeType'] !== 'video/mp4' && $file['size'] > 30 * 1024 * 1024, 422, 'Images can be up to 30 MB.');

        $accounts = $this->ownAccounts($request);
        $account = empty($file['accountId']) ? $accounts->latest()->first() : $accounts->findOrFail($file['accountId']);
        abort_unless($account, 409, 'Connect your Google Drive before uploading.');
        $id = (string) Str::uuid();
        try {
            $origin = $request->header('Origin') ?: config('postiz.frontend_url') ?: $request->root();
            $url = $drive->start($account, $file, $id, rtrim($origin, '/'));
        } catch (PublishException $e) {
            abort(422, $e->getMessage());
        } catch (ConnectionException) {
            abort(503, 'Google Drive is unavailable. Try again shortly.');
        }

        Cache::put('drive-media:'.$id, [
            'account' => $account->id, 'user' => $request->user()->id, 'organization' => $account->organization_id,
            'name' => $file['name'], 'type' => $file['mimeType'], 'size' => (int) $file['size'],
        ], now()->addHours(2));

        return response()->json(['uploadId' => $id, 'url' => $url], 201)->header('Cache-Control', 'no-store');
    }

    public function complete(Request $request, GoogleDriveMedia $drive, string $upload): JsonResponse
    {
        abort_unless($request->isJson(), 415, 'Use JSON upload metadata only.');
        $file = $request->validate(['fileId' => ['required', 'regex:/\A[A-Za-z0-9_-]{1,160}\z/']])['fileId'];
        $identity = Cache::get('drive-media:'.$upload);
        abort_unless($identity && $identity['user'] === $request->user()->id && $identity['organization'] === $request->attributes->get('organization')->id, 404);
        $account = $this->ownAccounts($request)->findOrFail($identity['account']);

        return Cache::lock('drive-media:complete:'.$upload, 45)->block(5, function () use ($request, $drive, $upload, $file, $account, $identity) {
            $path = 'drive/'.$upload;
            if ($media = Media::query()->where('disk_path', $path)->first()) {
                abort_unless($media->drive_file_id === $file, 409);

                return response()->json($media->forEditor($request));
            }
            try {
                $meta = $drive->metadata($account, $file);
            } catch (PublishException $e) {
                abort(422, $e->getMessage());
            } catch (ConnectionException) {
                abort(503, 'Google Drive is unavailable. Try again shortly.');
            }
            abort_unless(($meta['id'] ?? null) === $file && ($meta['ownedByMe'] ?? false) && ! ($meta['trashed'] ?? true)
                && data_get($meta, 'appProperties.postizUpload') === $upload && ($meta['mimeType'] ?? null) === $identity['type']
                && (int) ($meta['size'] ?? 0) === $identity['size'], 422, 'The file does not match the authorized Google Drive upload.');

            $media = Media::create([
                'organization_id' => $account->organization_id, 'disk_path' => $path, 'drive_file_id' => $file,
                'drive_owner_id' => $account->user_id, 'drive_account_email' => $account->email,
                'original_name' => $identity['name'], 'mime_type' => $identity['type'], 'file_size' => $identity['size'],
                'width' => max(0, (int) data_get($meta, 'imageMediaMetadata.width', 0)),
                'height' => max(0, (int) data_get($meta, 'imageMediaMetadata.height', 0)),
            ]);

            return response()->json($media->forEditor($request), 201);
        });
    }

    private function ownAccounts(Request $request): Builder
    {
        return GoogleWorkspaceAccount::query()->active()->where('drive_granted', true)
            ->where('organization_id', $request->attributes->get('organization')->id)
            ->where('user_id', $request->user()->id);
    }
}

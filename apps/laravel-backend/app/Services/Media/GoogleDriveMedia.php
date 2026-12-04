<?php

namespace App\Services\Media;

use App\Models\GoogleWorkspaceAccount;
use App\Models\Media;
use App\Services\GoogleWorkspaceService;
use App\Social\PublishException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class GoogleDriveMedia
{
    private const FILES = 'https://www.googleapis.com/drive/v3/files';

    public const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'video/mp4'];

    public function __construct(private GoogleWorkspaceService $google) {}

    public function start(GoogleWorkspaceAccount $account, array $file, string $uploadId, string $origin): string
    {
        $response = $this->client($account)->withHeaders([
            'Origin' => $origin,
            'X-Upload-Content-Type' => $file['mimeType'],
            'X-Upload-Content-Length' => (string) $file['size'],
        ])->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id', [
            'name' => $file['name'],
            'mimeType' => $file['mimeType'],
            'appProperties' => ['postizUpload' => $uploadId],
        ]);

        $location = $response->header('Location');
        if (! $response->successful() || ! preg_match('~\Ahttps://www\.googleapis\.com/upload/drive/v3/files\?[^\s#]+\z~', $location ?? '')) {
            throw new PublishException('Google Drive could not start the upload. Enable the Drive API and check the connected account.', retryable: false);
        }

        return $location;
    }

    public function metadata(GoogleWorkspaceAccount $account, string $file): array
    {
        $response = $this->client($account)->get(self::FILES.'/'.rawurlencode($file), [
            'fields' => 'id,ownedByMe,trashed,mimeType,size,appProperties,imageMediaMetadata(width,height)',
        ]);
        abort_unless($response->successful(), 422, 'Google Drive could not verify the uploaded file.');

        return $response->json();
    }

    public function download(Media $media, ?string $range = null): Response
    {
        $account = GoogleWorkspaceAccount::query()->active()
            ->where('organization_id', $media->organization_id)
            ->where('user_id', $media->drive_owner_id)
            ->where('email', $media->drive_account_email)
            ->where('drive_granted', true)->first();
        if (! $account) {
            throw new PublishException('Reconnect the Google account that owns this media.', retryable: false);
        }

        $client = $this->client($account)->timeout(120)->withOptions(['stream' => true]);
        if ($range !== null) {
            $client->withHeaders(['Range' => $range]);
        }
        $response = $client->get(self::FILES.'/'.rawurlencode($media->drive_file_id), ['alt' => 'media']);
        if (! $response->successful() && $response->status() !== 416) {
            throw new PublishException('Google Drive could not read this file. Check that it is still in Drive and reconnect the account if needed.', retryable: $response->serverError() || $response->status() === 429);
        }

        return $response;
    }

    private function client(GoogleWorkspaceAccount $account): PendingRequest
    {
        try {
            return Http::withToken($this->google->validAccessToken($account))->withoutRedirecting()->connectTimeout(8)->timeout(20);
        } catch (\RuntimeException) {
            throw new PublishException('Reconnect the Google account to use Drive media.', retryable: false);
        }
    }
}

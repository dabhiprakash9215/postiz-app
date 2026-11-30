<?php

namespace App\Social;

use App\Models\Post;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class TikTok extends OAuthChannel implements PublishSettings
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const API = 'https://open.tiktokapis.com/v2/';

    public function name(): string
    {
        return 'TikTok';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.tiktok_client_id') && (bool) config('postiz.tiktok_client_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function requiresVideo(): bool
    {
        return true;
    }

    public function attachmentError(int $count): ?string
    {
        return $count === 1 ? null : 'Attach one MP4 video to send to TikTok.';
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.tiktok.com/v2/auth/authorize/?'.http_build_query([
            'client_key' => config('postiz.tiktok_client_id'), 'response_type' => 'code', 'scope' => 'user.info.basic,video.upload',
            'redirect_uri' => $this->oauthCallback('tiktok'), 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'], 'redirect_uri' => $this->oauthCallback('tiktok'),
        ]));
        if (! isset($session['refresh_token'])) {
            throw new PublishException('TikTok did not grant refresh access. Reconnect the account.', retryable: false);
        }
        $profile = $this->client()->withToken($session['access_token'])->get(self::API.'user/info/', ['fields' => 'open_id,display_name']);
        $this->checkApi($profile);
        $id = $profile->json('data.user.open_id');
        $name = $profile->json('data.user.display_name');
        if (! is_string($id) || ! preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $id) || ! is_string($name) || trim($name) === '') {
            throw new PublishException('TikTok did not confirm the authorized account.', retryable: false);
        }

        return ['account_id' => $id, 'handle' => mb_substr($name, 0, 255)] + $session;
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.inboxConsent' => ['nullable', 'boolean'],
            'settings.content_posting_method' => ['nullable', 'in:UPLOAD'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return empty($settings['inboxConsent']) ? 'Confirm that you want to send this video to the TikTok inbox.' : null;
    }

    public function revoke(string $token): bool
    {
        $response = $this->client()->timeout(5)->asForm()->post(self::API.'oauth/revoke/', [
            'client_key' => config('postiz.tiktok_client_id'), 'client_secret' => config('postiz.tiktok_client_secret'), 'token' => $token,
        ]);

        return $response->successful() && $response->json('error') === null;
    }

    public function publish(Post $post): array
    {
        $error = $this->publishSettingsError($post->provider_settings ?? []) ?? $this->attachmentError($post->attachments->count());
        $video = $post->attachments->first();
        if ($error !== null || ! $video?->isVideo()) {
            throw new PublishException($error ?? 'Attach one MP4 video.', retryable: false);
        }
        $token = $this->refreshableToken($post, $this->renew(...));
        $client = $this->client()->withToken($token);
        $session = $post->provider_upload_session;
        $disk = Storage::disk('local');

        if ($session !== null) {
            if ($session['credential_version'] !== $post->connection->credential_version) {
                throw new PublishException('TikTok authorization changed during upload. Check the TikTok inbox.', retryable: false);
            }
            $status = $this->status($client, $session['id']);
            if ($status['receipt'] !== null) {
                return $status['receipt'];
            }
            if ($status['uploadPending'] !== true || $session['uploaded'] || $status['bytes'] !== 0) {
                throw new PublishException('TikTok is processing this video. Retry the saved upload to check delivery.', pending: true);
            }
            if ($session['expires'] <= now()->timestamp) {
                throw new PublishException('This TikTok upload session expired. Check the TikTok inbox before creating another upload.', retryable: false);
            }
        }
        if (! $disk->exists($video->disk_path)) {
            throw new PublishException('The video is missing from local storage.', retryable: false);
        }
        $size = $disk->size($video->disk_path);
        if ($size < 1 || $size > 50 * 1024 * 1024) {
            throw new PublishException('TikTok inbox uploads must be MP4 files of up to 50 MiB.', retryable: false);
        }
        $session ??= $this->start($post, $client, $size);
        if (! $this->authorizedWriteClaim($post)->exists()) {
            throw new PublishException('TikTok authorization or publishing state changed during upload.', retryable: false);
        }
        $this->upload($disk->readStream($video->disk_path), $session['url'], $size);
        $session['uploaded'] = true;
        $this->saveSession($post, $session);
        $status = $this->status($client, $session['id']);

        return $status['receipt'] ?? throw new PublishException('TikTok is processing this video. Retry the saved upload to check delivery.', pending: true);
    }

    private function start(Post $post, PendingRequest $client, int $size): array
    {
        $response = $this->write($post, fn () => $client->post(self::API.'post/publish/inbox/video/init/', ['source_info' => [
            'source' => 'FILE_UPLOAD', 'video_size' => $size, 'chunk_size' => $size, 'total_chunk_count' => 1,
        ]]));
        if ($response->json('error.code') === 'rate_limit_exceeded') {
            $this->writeClaim($post)->update(['provider_write_started_at' => null]);
        }
        $this->checkApi($response);
        $id = $response->json('data.publish_id');
        $url = $response->json('data.upload_url');
        if (! is_string($id) || ! preg_match('/\A[a-zA-Z0-9_.~-]{1,64}\z/', $id) || ! is_string($url)) {
            throw new PublishException('TikTok did not return a usable upload receipt.', retryable: false);
        }
        $this->validateUploadUrl($url);
        $session = ['id' => $id, 'url' => $url, 'credential_version' => $post->connection->credential_version,
            'expires' => now()->addHour()->timestamp, 'uploaded' => false];
        $this->saveSession($post, $session);

        return $session;
    }

    private function saveSession(Post $post, array $session): void
    {
        DB::transaction(function () use ($post, $session): void {
            $claim = $this->authorizedWriteClaim($post)->lockForUpdate()->first();
            if (! $claim) {
                throw new PublishException('TikTok authorization or publishing state changed during upload.', retryable: false);
            }
            $claim->update(['provider_upload_session' => $session]);
        });
    }

    private function upload(mixed $stream, string $url, int $size): void
    {
        $this->validateUploadUrl($url);
        if (! is_resource($stream)) {
            throw new PublishException('Could not read the video from local storage.');
        }
        try {
            $response = $this->client()->timeout(45)->withHeaders([
                'Content-Length' => (string) $size, 'Content-Range' => 'bytes 0-'.($size - 1).'/'.$size,
            ])->withBody(Utils::streamFor($stream), 'video/mp4')->put($url);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if (! in_array($response->status(), [200, 201], true)) {
            throw new PublishException('TikTok did not confirm the video upload. Retry the saved upload to check delivery.',
                retryable: in_array($response->status(), [206, 416, 429], true) || $response->serverError());
        }
    }

    private function status(PendingRequest $client, string $id): array
    {
        $response = $client->post(self::API.'post/publish/status/fetch/', ['publish_id' => $id]);
        $this->checkApi($response);
        $status = $response->json('data.status');
        if ($status === 'FAILED') {
            throw new PublishException('TikTok rejected the video. Check the video format and account permissions.', retryable: false);
        }
        $receipt = match ($status) {
            'SEND_TO_USER_INBOX' => ['id' => $id, 'url' => null, 'inbox_delivered' => true],
            'PUBLISH_COMPLETE' => ['id' => $id, 'url' => null],
            default => null,
        };

        return ['receipt' => $receipt, 'uploadPending' => $status === 'PROCESSING_UPLOAD', 'bytes' => $response->json('data.uploaded_bytes')];
    }

    private function checkApi(Response $response): void
    {
        $code = $response->json('error.code');
        if ($response->status() === 429 || $code === 'rate_limit_exceeded') {
            throw new PublishException('TikTok is rate limiting this account.', retryAfter: 60);
        }
        if (! $response->successful() || $code !== 'ok') {
            throw new PublishException('TikTok could not complete the request. Check account permissions and pending inbox uploads.',
                retryable: $response->serverError());
        }
    }

    private function validateUploadUrl(string $url): void
    {
        if (! preg_match('~\Ahttps://open-upload\.tiktokapis\.com/video/\?[^\s#]+\z~', $url)) {
            throw new PublishException('TikTok did not return a recognized video upload host.', retryable: false);
        }
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $params): Response
    {
        return $this->client()->asForm()->post(self::API.'oauth/token/', $params + [
            'client_key' => config('postiz.tiktok_client_id'), 'client_secret' => config('postiz.tiktok_client_secret'),
        ]);
    }
}

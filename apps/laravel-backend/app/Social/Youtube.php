<?php

namespace App\Social;

use App\Models\Post;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class Youtube extends OAuthChannel implements PublishSettings
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const UPLOAD = 'https://www.googleapis.com/upload/youtube/v3/videos';

    public function name(): string
    {
        return 'YouTube';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.youtube_client_id') && (bool) config('postiz.youtube_client_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function requiresVideo(): bool
    {
        return true;
    }

    public function attachmentError(int $count): ?string
    {
        return $count === 1 ? null : 'Attach one MP4 video to this YouTube post.';
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('postiz.youtube_client_id'), 'redirect_uri' => $this->oauthCallback('youtube'),
            'response_type' => 'code', 'state' => $state, 'access_type' => 'offline', 'prompt' => 'consent',
            'scope' => 'https://www.googleapis.com/auth/youtube.readonly https://www.googleapis.com/auth/youtube.upload',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'], 'redirect_uri' => $this->oauthCallback('youtube'),
        ]));
        $profile = $this->client()->withToken($session['access_token'])->get('https://www.googleapis.com/youtube/v3/channels', [
            'part' => 'snippet', 'mine' => 'true', 'maxResults' => 2,
        ]);
        $channels = $profile->json('items');
        $id = $profile->json('items.0.id');
        $name = $profile->json('items.0.snippet.title');
        if (! $profile->successful() || ! is_array($channels) || count($channels) !== 1
            || ! is_string($id) || ! preg_match('/\AUC[a-zA-Z0-9_-]{22}\z/', $id) || ! is_string($name) || $name === '') {
            throw new PublishException('Authorize the Google account for a single YouTube channel and try again.', retryable: false);
        }
        if (! isset($session['refresh_token'])) {
            throw new PublishException('YouTube did not grant offline access. Reconnect the channel and grant access.', retryable: false);
        }

        return ['account_id' => $id, 'handle' => $name] + $session;
    }

    public function settings(array $settings): array
    {
        if (is_array($settings['tags'] ?? null) && array_is_list($settings['tags'])) {
            $settings['tags'] = array_map(static fn ($tag) => is_array($tag) ? ($tag['label'] ?? null) : $tag, $settings['tags']);
        }

        return Validator::make(['settings' => $settings], [
            'settings.title' => ['nullable', 'string', 'max:100', 'not_regex:/[<>]/'],
            'settings.type' => ['nullable', 'in:public,private,unlisted'],
            'settings.selfDeclaredMadeForKids' => ['nullable', 'in:yes,no'],
            'settings.made_with_ai' => ['nullable', 'boolean'],
            'settings.tags' => ['nullable', 'array', 'list', 'max:100'],
            'settings.tags.*' => ['required', 'string', 'max:500', 'not_regex:/[<>]/'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        if (trim($settings['title'] ?? '') === '') {
            return 'Enter a YouTube video title.';
        }
        $tags = $settings['tags'] ?? [];
        $length = max(0, count($tags) - 1);
        foreach ($tags as $tag) {
            $length += mb_strlen($tag) + (preg_match('/\s/u', $tag) ? 2 : 0);
        }

        return $length > 500 ? 'YouTube tags must fit within 500 characters.' : null;
    }

    public function publish(Post $post): array
    {
        $settings = $post->provider_settings ?? [];
        $error = $this->publishSettingsError($settings) ?? $this->attachmentError($post->attachments->count());
        $media = $post->attachments->first();
        if ($error !== null || ! $media?->isVideo()) {
            throw new PublishException($error ?? 'Attach an MP4 video.', retryable: false);
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($media->disk_path)) {
            throw new PublishException('The video is missing from local storage.', retryable: false);
        }
        $size = $disk->size($media->disk_path);
        $token = $this->refreshableToken($post, $this->renew(...));
        $client = $this->client()->withToken($token);
        $session = $post->provider_upload_session;
        $offset = 0;
        if ($session !== null) {
            $url = $this->sessionUrl($session['url']);
            if ($session['credential_version'] !== $post->connection->credential_version) {
                throw new PublishException('YouTube authorization changed during upload. Check the channel for this video.', retryable: false);
            }
            $probe = (clone $client)->withHeaders(['Content-Length' => '0', 'Content-Range' => 'bytes */'.$size])
                ->withBody('', 'video/mp4')->put($url);
            if ($probe->status() !== 308) {
                return $this->receipt($probe);
            }
            $range = $probe->header('Range');
            if ($range !== '') {
                if (! preg_match('/\Abytes=0-([0-9]{1,12})\z/', $range, $matches) || (int) $matches[1] >= $size - 1) {
                    throw new PublishException('YouTube returned an invalid upload status.');
                }
                $offset = (int) $matches[1] + 1;
            }
        } else {
            $url = $this->start($post, $client, $settings, $size);
        }

        if (! $this->authorizedWriteClaim($post)->exists()) {
            throw new PublishException('YouTube authorization or publishing state changed during upload.', retryable: false);
        }
        $stream = $disk->readStream($media->disk_path);
        if (! is_resource($stream)) {
            throw new PublishException('Could not read the video from storage.');
        }
        $length = $size - $offset;
        try {
            $result = (clone $client)->timeout(55)->withHeaders([
                'Content-Length' => (string) $length, 'Content-Range' => 'bytes '.$offset.'-'.($size - 1).'/'.$size,
            ])->withBody(new LimitStream(Utils::streamFor($stream), $length, $offset), 'video/mp4')->put($url);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $this->receipt($result);
    }

    private function start(Post $post, PendingRequest $client, array $settings, int $size): string
    {
        $response = (clone $client)->withHeaders([
            'X-Upload-Content-Length' => (string) $size, 'X-Upload-Content-Type' => 'video/mp4',
        ])->post(self::UPLOAD.'?uploadType=resumable&part=snippet,status', [
            'snippet' => [
                'title' => $settings['title'], 'description' => $post->content, 'categoryId' => '22',
                ...(! empty($settings['tags']) ? ['tags' => $settings['tags']] : []),
            ],
            'status' => [
                'privacyStatus' => $settings['type'] ?? 'private',
                'selfDeclaredMadeForKids' => ($settings['selfDeclaredMadeForKids'] ?? 'no') === 'yes',
                'containsSyntheticMedia' => (bool) ($settings['made_with_ai'] ?? false),
            ],
        ]);
        if (! $response->successful()) {
            $this->failUpload($response);
        }
        $url = $this->sessionUrl($response->header('Location'));
        DB::transaction(function () use ($post, $url): void {
            $current = $this->authorizedWriteClaim($post)->lockForUpdate()->first();
            if (! $current || $current->provider_upload_session !== null) {
                throw new PublishException('YouTube publishing state changed before the upload started.', retryable: false);
            }
            $current->update(['provider_upload_session' => ['url' => $url, 'credential_version' => $post->connection->credential_version]]);
        });

        return $url;
    }

    private function receipt(Response $response): array
    {
        if (! $response->successful()) {
            $this->failUpload($response);
        }
        $id = $response->json('id');
        if (! is_string($id) || ! preg_match('/\A[a-zA-Z0-9_-]{11}\z/', $id)) {
            throw new PublishException('YouTube did not return a usable video receipt. Retry the saved post to check the upload.');
        }

        return ['id' => $id, 'url' => 'https://www.youtube.com/watch?v='.$id];
    }

    private function failUpload(Response $response): never
    {
        if (in_array($response->status(), [308, 429], true) || $response->serverError()) {
            throw new PublishException('YouTube did not finish the upload. Retry the saved post to resume it.',
                retryAfter: $response->status() === 429 ? 60 : 0);
        }
        if ($response->status() === 404) {
            throw new PublishException('YouTube could not find the upload session. Check your channel before creating another post.', retryable: false);
        }

        throw new PublishException('YouTube rejected the upload. Check the channel permissions and video settings.', retryable: false);
    }

    private function sessionUrl(string $url): string
    {
        if (! preg_match('~\Ahttps://(?:www\.googleapis\.com|youtube\.googleapis\.com)/upload/youtube/v3/videos\?[^\s#]+\z~', $url)
            || ! preg_match('/[?&]upload_id=[a-zA-Z0-9_.%-]+(?:&|$)/', $url)) {
            throw new PublishException('YouTube did not return a valid upload session.', retryable: false);
        }

        return $url;
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $form): Response
    {
        return $this->client()->asForm()->post('https://oauth2.googleapis.com/token', $form + [
            'client_id' => config('postiz.youtube_client_id'), 'client_secret' => config('postiz.youtube_client_secret'),
        ]);
    }
}

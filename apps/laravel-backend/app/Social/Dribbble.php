<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Support\Facades\Validator;

class Dribbble extends OAuthChannel implements PublishSettings
{
    public function name(): string
    {
        return 'Dribbble';
    }

    public function enabled(): bool
    {
        return (bool) (config('postiz.dribbble_client_id') && config('postiz.dribbble_client_secret'));
    }

    public function attachmentError(int $count): ?string
    {
        return $count === 1 ? null : 'Dribbble requires exactly one image attachment.';
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://dribbble.com/oauth/authorize?'.http_build_query([
            'client_id' => config('postiz.dribbble_client_id'),
            'redirect_uri' => $this->oauthCallback('dribbble'),
            'response_type' => 'code',
            'scope' => 'public upload',
            'state' => $state,
        ]);
    }

    public function connect(array $credentials): array
    {
        if (! $this->enabled()) {
            throw new PublishException('Dribbble is unavailable in the server configuration.', retryable: false);
        }

        $tokenResponse = $this->client()->post('https://dribbble.com/oauth/token?'.http_build_query([
            'client_id' => config('postiz.dribbble_client_id'),
            'client_secret' => config('postiz.dribbble_client_secret'),
            'code' => $credentials['code'],
            'redirect_uri' => $this->oauthCallback('dribbble'),
        ]));

        $accessToken = $tokenResponse->json('access_token');
        if (! $tokenResponse->successful() || ! is_string($accessToken) || $accessToken === '') {
            throw new PublishException('Dribbble could not authorize this account.', retryable: false);
        }

        $userResponse = $this->client()->withToken($accessToken)->get('https://api.dribbble.com/v2/user');
        $user = $userResponse->json();
        if (! $userResponse->successful() || empty($user['id'])) {
            throw new PublishException('Dribbble could not load user profile.', retryable: false);
        }

        return [
            'account_id' => (string) $user['id'],
            'handle' => (string) ($user['login'] ?? $user['name'] ?? $user['id']),
            'access_token' => $accessToken,
            'picture' => $user['avatar_url'] ?? null,
        ];
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.title' => ['required', 'string', 'max:255'],
            'settings.team' => ['nullable', 'string', 'max:128'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return empty($settings['title']) ? 'Dribbble shots require a title.' : null;
    }

    public function publish(Post $post): array
    {
        $media = $post->media()->orderBy('post_media.position')->first();
        if (! $media) {
            throw new PublishException('Dribbble requires one image attachment.', retryable: false);
        }

        $token = $this->token($post);
        $settings = $post->provider_settings ?? [];
        $bytes = $this->image($media);

        $payload = array_filter([
            'title' => $settings['title'] ?? 'Shot',
            'description' => $post->content,
            'team_id' => $settings['team'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== '');

        $response = $this->write($post, fn () => $this->client()
            ->withToken($token)
            ->attach('image', $bytes, $media->drive_file_id ? $media->uploadName() : ($media->original_name ?: 'shot.png'))
            ->post('https://api.dribbble.com/v2/shots', $payload));

        $location = $response->header('Location') ?: null;
        $id = $location ? basename((string) parse_url($location, PHP_URL_PATH)) : null;

        return $this->receipt($id, $location);
    }
}

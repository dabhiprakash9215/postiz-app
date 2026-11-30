<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Support\Facades\Validator;

class MeWe extends OAuthChannel implements PublishSettings
{
    public function name(): string
    {
        return 'MeWe';
    }

    public function enabled(): bool
    {
        return (bool) (config('postiz.mewe_app_id') && config('postiz.mewe_api_key'));
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    private function host(): string
    {
        return rtrim((string) config('postiz.mewe_host', 'https://mewe.com'), '/');
    }

    private function meweHeaders(?string $token = null): array
    {
        return array_filter([
            'X-App-Id' => (string) config('postiz.mewe_app_id'),
            'X-Api-Key' => (string) config('postiz.mewe_api_key'),
            'Authorization' => $token ? "Bearer {$token}" : null,
        ]);
    }

    public function authorizationUrl(string $state): string
    {
        return $this->host().'/login?'.http_build_query([
            'client_id' => config('postiz.mewe_app_id'),
            'redirect_uri' => $this->oauthCallback('mewe'),
            'state' => $state,
        ]);
    }

    public function connect(array $credentials): array
    {
        if (! $this->enabled()) {
            throw new PublishException('MeWe is unavailable in the server configuration.', retryable: false);
        }

        $tokenResponse = $this->client()->withHeaders($this->meweHeaders())->get($this->host().'/api/dev/token', [
            'loginRequestToken' => $credentials['code'],
        ]);

        $apiToken = $tokenResponse->json('apiToken') ?? $tokenResponse->json('access_token');
        if (! $tokenResponse->successful() || ! is_string($apiToken) || $apiToken === '') {
            throw new PublishException('MeWe could not exchange login token.', retryable: false);
        }

        $meResponse = $this->client()->withHeaders($this->meweHeaders($apiToken))->get($this->host().'/api/dev/users/me');
        $user = $meResponse->json();
        if (! $meResponse->successful() || empty($user['id'])) {
            throw new PublishException('MeWe could not load user profile.', retryable: false);
        }

        return [
            'account_id' => (string) $user['id'],
            'handle' => (string) ($user['name'] ?? $user['handle'] ?? $user['id']),
            'access_token' => $apiToken,
            'picture' => $user['avatarUrl'] ?? null,
        ];
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.group' => ['nullable', 'string', 'max:128'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return null;
    }

    public function publish(Post $post): array
    {
        $token = $this->token($post);
        $settings = $post->provider_settings ?? [];
        $groupId = $settings['group'] ?? null;

        $endpoint = $groupId
            ? $this->host()."/api/dev/groups/{$groupId}/posts"
            : $this->host().'/api/dev/posts';

        $published = $this->write($post, fn () => $this->client()
            ->withHeaders($this->meweHeaders($token))
            ->post($endpoint, ['text' => $post->content]))->json();

        return $this->receipt($published['id'] ?? null, $published['url'] ?? null);
    }
}

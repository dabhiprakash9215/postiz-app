<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Support\Facades\Validator;

class Skool extends DirectChannel implements PublishSettings
{
    private const API = 'https://api2.skool.com/';

    public function name(): string
    {
        return 'Skool';
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function fields(): array
    {
        return [
            [
                'key' => 'auth_token',
                'label' => 'Skool auth_token cookie',
                'type' => 'password',
                'validation' => '/^.{10,}$/',
                'hint' => 'Copy auth_token from your logged-in skool.com browser cookies.',
            ],
            [
                'key' => 'client_id',
                'label' => 'Skool client_id cookie',
                'type' => 'password',
                'validation' => '/^.{5,}$/',
                'hint' => 'Copy client_id from your logged-in skool.com browser cookies.',
            ],
        ];
    }

    public function rules(): array
    {
        return [
            'auth_token' => ['required', 'string', 'min:10', 'max:2048'],
            'client_id' => ['required', 'string', 'min:5', 'max:512'],
        ];
    }

    public function connect(array $credentials): array
    {
        $authToken = trim((string) $credentials['auth_token']);
        $clientId = trim((string) $credentials['client_id']);
        $cookieHeader = "auth_token={$authToken}; client_id={$clientId}";

        $response = $this->client()->withHeaders(['Cookie' => $cookieHeader])->get(self::API.'self');
        $user = $response->json();

        if (! $response->successful() || empty($user['id'])) {
            throw new PublishException('Skool could not verify your session cookies.', retryable: false);
        }

        return [
            'account_id' => (string) $user['id'],
            'handle' => (string) ($user['name'] ?? $user['email'] ?? $user['id']),
            'access_token' => json_encode(['auth_token' => $authToken, 'client_id' => $clientId], JSON_THROW_ON_ERROR),
            'picture' => $user['metadata']['picture_profile'] ?? null,
        ];
    }

    public function groups(SocialConnection $channel): array
    {
        $cookies = json_decode((string) $channel->access_token, true) ?: [];
        $cookieHeader = 'auth_token='.($cookies['auth_token'] ?? '').'; client_id='.($cookies['client_id'] ?? '');

        $response = $this->client()->withHeaders(['Cookie' => $cookieHeader])->get(self::API.'self/groups');
        if (! $response->successful()) {
            return [];
        }

        return $response->json('groups', []);
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.group' => ['required', 'string', 'max:128'],
            'settings.title' => ['required', 'string', 'max:255'],
            'settings.label' => ['nullable', 'string', 'max:128'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        if (empty($settings['group']) || empty($settings['title'])) {
            return 'Skool posts require a group and a title.';
        }

        return null;
    }

    public function publish(Post $post): array
    {
        $cookies = json_decode($this->token($post), true) ?: [];
        $cookieHeader = 'auth_token='.($cookies['auth_token'] ?? '').'; client_id='.($cookies['client_id'] ?? '');
        $settings = $post->provider_settings ?? [];
        $group = $settings['group'] ?? '';

        $payload = array_filter([
            'post_type' => 'generic',
            'group_id' => $group,
            'metadata' => [
                'title' => $settings['title'] ?? 'Post',
                'content' => $post->content,
                'action' => 0,
            ],
            'label_id' => $settings['label'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== '');

        $published = $this->write($post, fn () => $this->client()
            ->withHeaders(['Cookie' => $cookieHeader])
            ->post(self::API."groups/{$group}/posts", $payload))->json();

        $postId = $published['post']['id'] ?? ($published['id'] ?? null);
        $slug = $published['post']['name'] ?? null;

        return $this->receipt($postId, $slug ? "https://www.skool.com/{$group}/{$slug}" : null);
    }
}

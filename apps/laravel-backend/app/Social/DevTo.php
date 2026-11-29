<?php

namespace App\Social;

use App\Models\Post;

class DevTo extends ArticleChannel
{
    private const API = 'https://dev.to/api/';

    public function name(): string
    {
        return 'Dev.to';
    }

    protected function tagLimit(): int
    {
        return 4;
    }

    protected function tagPattern(): string
    {
        return '/\A[a-z0-9]{1,30}\z/i';
    }

    public function connect(array $credentials): array
    {
        $key = $credentials['apiKey'];
        $response = $this->client()->withHeader('api-key', $key)->get(self::API.'users/me');
        $user = $response->json();
        if (! $response->successful() || ! is_int($user['id'] ?? null) || ! is_string($user['username'] ?? null)) {
            throw new PublishException('Dev.to could not verify the API key.', retryable: false);
        }

        return ['account_id' => (string) $user['id'], 'handle' => $user['username'], 'access_token' => $key];
    }

    public function publish(Post $post): array
    {
        $settings = $post->provider_settings;
        $article = array_filter([
            'title' => $settings['title'], 'body_markdown' => $post->content, 'published' => true,
            'tags' => implode(',', array_map('strtolower', $settings['tags'] ?? [])),
            'canonical_url' => $settings['canonical'] ?? null, 'main_image' => $settings['cover'] ?? null,
        ], static fn ($value): bool => $value !== null && $value !== '');
        $client = $this->client()->withHeader('api-key', $this->token($post));
        $published = $this->write($post, fn () => $client->post(self::API.'articles', ['article' => $article]))->json();

        return $this->receipt($published['id'] ?? null, $published['url'] ?? null);
    }
}

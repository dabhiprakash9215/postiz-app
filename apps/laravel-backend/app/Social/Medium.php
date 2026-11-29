<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;

class Medium extends ArticleChannel
{
    private const API = 'https://api.medium.com/v1/';

    public function name(): string
    {
        return 'Medium';
    }

    public function fields(): array
    {
        return [[
            'key' => 'apiKey',
            'label' => 'Integration token',
            'type' => 'password',
            'validation' => '/^.{3,}$/',
            'hint' => 'Generate a Medium integration token in your Medium Security & apps settings.',
        ]];
    }

    public function rules(): array
    {
        return ['apiKey' => ['required', 'string', 'min:3', 'max:512']];
    }

    protected function tagLimit(): int
    {
        return 5;
    }

    protected function tagPattern(): string
    {
        return '/\A.{1,25}\z/';
    }

    public function connect(array $credentials): array
    {
        $token = trim((string) $credentials['apiKey']);
        $response = $this->client()->withToken($token)->get(self::API.'me');
        $user = $response->json('data');

        if (! $response->successful() || empty($user['id']) || empty($user['username'])) {
            throw new PublishException('Medium could not verify the integration token.', retryable: false);
        }

        return [
            'account_id' => (string) $user['id'],
            'handle' => (string) $user['username'],
            'access_token' => $token,
            'picture' => $user['imageUrl'] ?? null,
        ];
    }

    public function publications(SocialConnection $channel): array
    {
        $response = $this->client()->withToken($channel->access_token)
            ->get(self::API."users/{$channel->account_id}/publications");

        if (! $response->successful()) {
            return [];
        }

        return $response->json('data', []);
    }

    public function publish(Post $post): array
    {
        $settings = $post->provider_settings ?? [];
        $token = $this->token($post);
        $accountId = $post->connection->account_id;
        $publication = $settings['publication'] ?? null;

        $endpoint = $publication
            ? self::API."publications/{$publication}/posts"
            : self::API."users/{$accountId}/posts";

        $body = array_filter([
            'title' => $settings['title'] ?? 'Untitled',
            'contentFormat' => 'markdown',
            'content' => $post->content,
            'tags' => array_values(array_slice($settings['tags'] ?? [], 0, 5)),
            'canonicalUrl' => $settings['canonical'] ?? null,
            'publishStatus' => 'public',
        ], static fn ($value): bool => $value !== null && $value !== '' && $value !== []);

        $published = $this->write($post, fn () => $this->client()->withToken($token)->post($endpoint, $body))->json('data', []);

        return $this->receipt($published['id'] ?? null, $published['url'] ?? null);
    }
}

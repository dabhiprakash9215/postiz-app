<?php

namespace App\Social;

use App\Models\Post;

class WordPress extends SelfHostedArticle
{
    public function name(): string
    {
        return 'WordPress';
    }

    protected function siteConfiguration(): string
    {
        return 'wordpress_site_urls';
    }

    protected function listSettings(): array
    {
        return ['tags', 'categories'];
    }

    protected function settingsRules(): array
    {
        return [
            'settings.title' => ['nullable', 'string', 'max:128'],
            'settings.tags' => ['nullable', 'array', 'list', 'max:20'],
            'settings.tags.*' => ['integer', 'min:1', 'max:2147483647', 'distinct'],
            'settings.categories' => ['nullable', 'array', 'list', 'max:20'],
            'settings.categories.*' => ['integer', 'min:1', 'max:2147483647', 'distinct'],
            'settings.featured_media' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ];
    }

    public function connect(array $credentials): array
    {
        $origin = $this->origin($credentials['url']);
        $token = $this->basicToken($credentials);
        $response = $this->siteClient($token)->get($origin.'/wp-json/wp/v2/users/me', ['context' => 'edit']);
        $user = $response->json();
        if (! $response->successful() || ! is_int($user['id'] ?? null)
            || ($user['capabilities']['publish_posts'] ?? false) !== true) {
            throw new PublishException('WordPress could not verify a user with permission to publish posts.', retryable: false);
        }

        return [
            'account_id' => hash('sha256', $origin.'|'.$user['id']), 'handle' => $user['name'] ?? parse_url($origin, PHP_URL_HOST),
            'access_token' => $token, 'service_origin' => $origin,
        ];
    }

    public function publish(Post $post): array
    {
        $token = $this->token($post);
        $origin = $this->origin((string) $post->connection->service_origin);
        $settings = $post->provider_settings;
        $body = array_filter([
            'title' => $settings['title'], 'content' => MarkdownContent::toHtml($post->content), 'status' => 'publish',
            'categories' => array_map('intval', $settings['categories'] ?? []),
            'tags' => array_map('intval', $settings['tags'] ?? []),
            'featured_media' => isset($settings['featured_media']) ? (int) $settings['featured_media'] : null,
        ], static fn ($value): bool => $value !== null && $value !== []);
        $response = $this->write($post, fn () => $this->siteClient($token)->post($origin.'/wp-json/wp/v2/posts', $body));
        if ($response->json('status') !== 'publish') {
            throw new PublishException('WordPress did not confirm publication. Check the post on the site.', retryable: false);
        }

        return $this->receipt($response->json('id'), $response->json('link'));
    }
}

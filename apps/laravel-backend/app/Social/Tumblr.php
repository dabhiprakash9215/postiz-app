<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Validator;

class Tumblr extends OAuthChannel implements PageOAuth, PublishSettings
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const API = 'https://api.tumblr.com/v2/';

    public function name(): string
    {
        return 'Tumblr';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.tumblr_client_id') && (bool) config('postiz.tumblr_client_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.tumblr.com/oauth2/authorize?'.http_build_query([
            'client_id' => config('postiz.tumblr_client_id'), 'redirect_uri' => $this->oauthCallback('tumblr'),
            'response_type' => 'code', 'state' => $state, 'scope' => 'write offline_access',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'],
            'redirect_uri' => $this->oauthCallback('tumblr'),
        ])) + ['refresh_token' => null];
    }

    public function pages(string $token): array
    {
        $profile = $this->client()->withToken($token)->get(self::API.'user/info');
        $blogs = $profile->json('response.user.blogs');
        if (! $profile->successful() || ! is_array($blogs)) {
            throw new PublishException('Tumblr could not load blogs. Check the account permissions.');
        }
        $pages = [];
        foreach ($blogs as $blog) {
            $name = $blog['name'] ?? null;
            if (! is_string($name) || ! preg_match('/\A[a-z0-9-]{1,64}\z/i', $name)) {
                continue;
            }
            $pages[] = [
                'id' => $name, 'name' => is_string($blog['title'] ?? null) && $blog['title'] !== '' ? $blog['title'] : $name,
                'username' => $name, 'primary' => (bool) ($blog['primary'] ?? false),
            ];
        }

        return $pages;
    }

    public function pageCredentials(array $credentials, array $page): array
    {
        return ['account_id' => $page['id'], 'handle' => $page['name']] + $credentials;
    }

    public function settings(array $settings): array
    {
        foreach (['link', 'sourceUrl'] as $field) {
            if (is_string($settings[$field] ?? null) && str_starts_with(strtolower($settings[$field]), 'www.')) {
                $settings[$field] = 'https://'.$settings[$field];
            }
        }

        return Validator::make(['settings' => $settings], [
            'settings.title' => ['nullable', 'string', 'max:4096'],
            'settings.link' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.sourceUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.tags' => ['nullable', 'string', 'max:4096'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return null;
    }

    public function publish(Post $post): array
    {
        $token = $this->refreshableToken($post, $this->renew(...));
        $client = $this->client()->withToken($token);
        $settings = $post->provider_settings ?? [];
        $content = [];
        if (! empty($settings['title'])) {
            $content[] = ['type' => 'text', 'subtype' => 'heading1', 'text' => $settings['title']];
        }
        foreach (mb_str_split($post->content, 4096, 'UTF-8') as $text) {
            if ($text !== '') {
                $content[] = ['type' => 'text', 'text' => $text];
            }
        }
        if (! empty($settings['link'])) {
            $content[] = ['type' => 'link', 'url' => $settings['link']];
        }
        foreach ($post->attachments as $position => $image) {
            $identifier = 'media-'.$position;
            $content[] = [
                'type' => 'image', 'media' => [['identifier' => $identifier, 'type' => $image->mime_type,
                    'width' => $image->width, 'height' => $image->height]],
                'alt_text' => $image->pivot->alt ?? $image->alt ?? '',
            ];
            $client->attach($identifier, $this->image($image), basename($image->disk_path), ['Content-Type' => $image->mime_type]);
        }
        $payload = array_filter([
            'content' => $content, 'state' => 'published', 'tags' => $settings['tags'] ?? null, 'source_url' => $settings['sourceUrl'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');
        $blog = rawurlencode($post->connection->account_id);
        $url = self::API.'blog/'.$blog.'/posts';
        $response = $this->write($post, fn () => $post->attachments->isEmpty()
            ? $client->post($url, $payload)
            : $client->attach('json', json_encode($payload, JSON_THROW_ON_ERROR), null, ['Content-Type' => 'application/json'])->post($url));
        $id = $response->json('response.id_string') ?? $response->json('response.post_id') ?? $response->json('response.id');
        if ((! is_string($id) && ! is_int($id)) || ! preg_match('/\A[0-9]{1,30}\z/', (string) $id)) {
            throw new PublishException('Tumblr did not return a usable post receipt.', retryable: false);
        }

        return ['id' => (string) $id, 'url' => 'https://www.tumblr.com/'.$blog.'/'.$id];
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $form): Response
    {
        return $this->client()->asForm()->post(self::API.'oauth2/token', $form + [
            'client_id' => config('postiz.tumblr_client_id'), 'client_secret' => config('postiz.tumblr_client_secret'),
        ]);
    }

    protected function client(): PendingRequest
    {
        return parent::client()->withUserAgent('Postiz Laravel');
    }
}

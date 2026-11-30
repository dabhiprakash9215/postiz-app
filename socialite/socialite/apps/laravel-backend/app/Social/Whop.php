<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Validator;

class Whop extends OAuthChannel implements Comments, MarkdownPublisher
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const ORIGIN = 'https://api.whop.com/';
    private const API = self::ORIGIN.'api/v1/';
    private const POST_ID = '/\A[a-zA-Z0-9_-]{1,128}\z/';

    public function name(): string
    {
        return 'Whop';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.whop_client_id') && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function authorizationUrl(string $state): string
    {
        return self::ORIGIN.'oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => config('postiz.whop_client_id'), 'redirect_uri' => $this->oauthCallback('whop'),
            'scope' => 'openid profile forum:post:create forum:read company:basic:read',
            'state' => $state, 'nonce' => $this->pkceVerifier('whop-nonce', $state),
            'code_challenge' => $this->pkceChallenge('whop', $state), 'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'],
            'redirect_uri' => $this->oauthCallback('whop'), 'code_verifier' => $this->pkceVerifier('whop', $credentials['state']),
        ]));
        if (! isset($session['refresh_token'])) {
            throw new PublishException('Whop did not grant refresh access. Reconnect the account.', retryable: false);
        }
        $profile = $this->client()->withToken($session['access_token'])->get(self::ORIGIN.'oauth/userinfo');
        $id = $profile->json('sub');
        $name = $profile->json('name') ?: ($profile->json('preferred_username') ?: $id);
        if (! $profile->successful() || ! $this->validId($id, 'user') || ! is_string($name)) {
            throw new PublishException('Whop did not confirm the authorized account.', retryable: false);
        }

        return ['account_id' => $id, 'handle' => mb_substr($name, 0, 255)] + $session;
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.company' => ['nullable', 'string', 'regex:/\Abiz_[a-zA-Z0-9_-]{1,120}\z/'],
            'settings.experience' => ['nullable', 'string', 'regex:/\Aexp_[a-zA-Z0-9_-]{1,120}\z/'],
            'settings.title' => ['nullable', 'string', 'max:255'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return empty($settings['company']) || empty($settings['experience']) ? 'Select a company and Whop forum.' : null;
    }

    public function companies(SocialConnection $channel): array
    {
        $companies = [];
        foreach ($this->listRecords($this->accountClient($channel), 'accounts', []) as $company) {
            if ($this->validId($company['id'] ?? null, 'biz') && is_string($company['title'] ?? null)) {
                $companies[$company['id']] = ['id' => $company['id'], 'name' => $company['title']];
            }
        }

        return array_values($companies);
    }

    public function experiences(SocialConnection $channel, string $company): array
    {
        return iterator_to_array($this->forums($this->accountClient($channel), $company), preserve_keys: false);
    }

    public function publish(Post $post): array
    {
        return $this->send($post, null, null);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS replies to the previous comment, or to the post for the first one,
        // and links the comment to the root post.
        return $this->send($post, $previousId ?? $rootId, $rootId);
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function send(Post $post, ?string $parent, ?string $root): array
    {
        $settings = $post->provider_settings ?? [];
        $error = $this->publishSettingsError($settings);
        if ($error !== null) {
            throw new PublishException($error, retryable: false);
        }
        $client = $this->accountClient($post->connection);
        $experience = $settings['experience'];
        foreach ($this->forums($client, $settings['company']) as $forum) {
            if ($forum['id'] === $experience) {
                return $this->publishForumPost($post, $client, $experience, $parent ? null : ($settings['title'] ?? null), $parent, $root);
            }
        }

        throw new PublishException('Whop did not list this forum under the selected company. Choose the forum again.', retryable: false);
    }

    private function publishForumPost(Post $post, PendingRequest $client, string $experience, ?string $title, ?string $parent = null, ?string $root = null): array
    {
        foreach (array_filter([$parent, $root]) as $reference) {
            if (! preg_match(self::POST_ID, $reference)) {
                throw new PublishException('Whop can only reply to a forum post.', retryable: false);
            }
        }
        $response = $this->write($post, fn () => $client->post(self::API.'forum_posts', [
            'experience_id' => $experience, 'content' => $post->content,
            ...($title !== null ? ['title' => $title] : []), ...($parent !== null ? ['parent_id' => $parent] : []),
        ]));
        $id = $response->json('id');
        if (! is_string($id) || ! preg_match(self::POST_ID, $id)) {
            throw new PublishException('Whop did not return a usable forum post receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://whop.com/experiences/'.$experience.'/'.($root ?? $id)];
    }

    private function forums(PendingRequest $client, string $company): iterable
    {
        foreach ($this->listRecords($client, 'forums', ['account_id' => $company]) as $forum) {
            $experience = $forum['experience'] ?? [];
            if ($this->validId($experience['id'] ?? null, 'exp') && is_string($experience['name'] ?? null)) {
                yield ['id' => $experience['id'], 'name' => $experience['name']];
            }
        }
    }

    private function listRecords(PendingRequest $client, string $resource, array $query): iterable
    {
        $query['first'] = 50;
        $seen = [];
        do {
            $response = (clone $client)->timeout(5)->get(self::API.$resource, $query);
            $items = $response->json('data');
            if (! $response->successful() || ! is_array($items)) {
                throw new PublishException('Whop could not load '.$resource.'. Check the connection and permissions.',
                    retryable: $response->serverError() || $response->status() === 429);
            }
            foreach ($items as $item) {
                if (is_array($item)) {
                    yield $item;
                }
            }
            $cursor = $response->json('page_info.end_cursor');
            if ($response->json('page_info.has_next_page') === false || ! is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
                break;
            }
            $seen[$cursor] = true;
            $query['after'] = $cursor;
        } while (count($seen) < 10);
    }

    private function accountClient(SocialConnection $channel): PendingRequest
    {
        $token = $this->refreshableConnectionToken($channel, $this->renew(...));

        return $this->client()->withToken($token);
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $params): Response
    {
        $secret = config('postiz.whop_client_secret');

        return $this->client()->post(self::ORIGIN.'oauth/token', $params + [
            'client_id' => config('postiz.whop_client_id'),
            ...($secret ? ['client_secret' => $secret] : []),
        ]);
    }

    private function validId(mixed $id, string $type): bool
    {
        return is_string($id) && preg_match('/\A'.$type.'_[a-zA-Z0-9_-]{1,120}\z/', $id) === 1;
    }
}

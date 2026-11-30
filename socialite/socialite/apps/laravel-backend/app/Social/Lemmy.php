<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Support\Facades\Validator;

class Lemmy extends DirectChannel implements Comments, MarkdownPublisher
{
    public function name(): string
    {
        return 'Lemmy';
    }

    public function enabled(): bool
    {
        return $this->origins() !== [];
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function fields(): array
    {
        return [
            ['key' => 'service', 'label' => 'Instance URL', 'type' => 'text', 'validation' => '/^https:\/\//', 'defaultValue' => $this->origins()[0] ?? ''],
            ['key' => 'identifier', 'label' => 'Username or email', 'type' => 'text', 'validation' => '/^.+$/'],
            ['key' => 'password', 'label' => 'Password', 'type' => 'password', 'validation' => '/^.+$/'],
            ['key' => 'totp', 'label' => 'Two-factor code (if enabled)', 'type' => 'password', 'validation' => '/^(?:[0-9]{6})?$/', 'optional' => true],
        ];
    }

    public function rules(): array
    {
        return [
            'service' => ['required', 'url:https', 'max:255'],
            'identifier' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string', 'max:512'],
            'totp' => ['nullable', 'regex:/\A[0-9]{6}\z/'],
        ];
    }

    public function connect(array $credentials): array
    {
        $origin = $this->origin($credentials['service']);
        $login = $this->client()->post($origin.'/api/v3/user/login', [
            'username_or_email' => $credentials['identifier'], 'password' => $credentials['password'],
            ...(! empty($credentials['totp']) ? ['totp_2fa_token' => $credentials['totp']] : []),
        ]);
        $token = $login->json('jwt');
        if (! $login->successful() || ! is_string($token) || ! preg_match('/\A[A-Za-z0-9_.-]{1,4096}\z/', $token)) {
            throw new PublishException('Lemmy could not sign in. Check the instance, credentials and two-factor code.', retryable: false);
        }
        $profile = $this->client()->withToken($token)->get($origin.'/api/v3/site');
        $person = $profile->json('my_user.local_user_view.person');
        if (! $profile->successful() || ! $this->validId($person['id'] ?? null) || ! is_string($person['name'] ?? null)) {
            throw new PublishException('Lemmy did not return the signed-in account.', retryable: false);
        }

        return [
            'account_id' => hash('sha256', $origin).':'.$person['id'], 'handle' => $person['name'].'@'.parse_url($origin, PHP_URL_HOST),
            'access_token' => $token, 'service_origin' => $origin,
        ];
    }

    public function settings(array $settings): array
    {
        if (is_string($settings['community'] ?? null)) {
            $settings['community'] = preg_replace('~\A(?:!|/?c/)~', '', trim($settings['community']));
        }

        return Validator::make(['settings' => $settings], [
            'settings.title' => ['nullable', 'string', 'min:3', 'max:200'],
            'settings.community' => ['nullable', 'string', 'max:250', 'regex:/\A[a-z0-9_]{1,64}(?:@[a-z0-9.-]+)?\z/i'],
            'settings.link' => ['nullable', 'url:http,https', 'max:2048'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        if (trim($settings['title'] ?? '') === '') {
            return 'Enter a Lemmy post title.';
        }

        return empty($settings['community']) ? 'Enter a Lemmy community.' : null;
    }

    public function publish(Post $post): array
    {
        $settings = $post->provider_settings ?? [];
        $error = $this->publishSettingsError($settings);
        if ($error !== null) {
            throw new PublishException($error, retryable: false);
        }
        $origin = $this->origin($post->connection->service_origin ?? '');
        $client = $this->client()->withToken($this->token($post));
        $community = $client->get($origin.'/api/v3/community', ['name' => $settings['community']]);
        $id = $community->json('community_view.community.id');
        if ($community->status() === 429 || $community->serverError()) {
            throw new PublishException('Lemmy could not look up the community. Try again later.', retryAfter: $community->status() === 429 ? 60 : 0);
        }
        if (! $community->successful() || ! $this->validId($id)) {
            throw new PublishException('Lemmy could not find the community. Check its name and channel permissions.', retryable: false);
        }
        $response = $this->write($post, fn () => $client->post($origin.'/api/v3/post', [
            'community_id' => (int) $id, 'name' => $settings['title'], 'body' => $post->content,
            ...(! empty($settings['link']) ? ['url' => $settings['link']] : []),
        ]));
        $postId = $response->json('post_view.post.id');
        if (! $this->validId($postId)) {
            throw new PublishException('Lemmy did not return a usable post receipt.', retryable: false);
        }

        return ['id' => (string) $postId, 'url' => $origin.'/post/'.$postId];
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS comments on the post itself (post_id), without a parent comment.
        if (! $this->validId($rootId) || $post->attachments->isNotEmpty()) {
            throw new PublishException('Lemmy comments are text only and need a published post.', retryable: false);
        }
        $origin = $this->origin($post->connection->service_origin ?? '');
        $client = $this->client()->withToken($this->token($post));
        $response = $this->write($post, fn () => $client->post($origin.'/api/v3/comment', [
            'post_id' => (int) $rootId, 'content' => $post->content,
        ]));
        $commentId = $response->json('comment_view.comment.id');
        if (! $this->validId($commentId)) {
            throw new PublishException('Lemmy did not return a usable comment receipt.', retryable: false);
        }

        return ['id' => (string) $commentId, 'url' => $origin.'/comment/'.$commentId];
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function origin(string $url): string
    {
        $origin = strtolower(rtrim(trim($url), '/'));
        if (! in_array($origin, $this->origins(), true)) {
            throw new PublishException('This Lemmy instance is unavailable in the server configuration.', retryable: false);
        }

        return $origin;
    }

    private function origins(): array
    {
        return array_values(array_filter(array_map(static fn (string $url) => strtolower(rtrim(trim($url), '/')),
            explode(',', (string) config('postiz.lemmy_instance_urls'))),
            static fn (string $url) => strlen($url) <= 220 && preg_match('~\Ahttps://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z~', $url) === 1));
    }

    private function validId(mixed $id): bool
    {
        return (is_int($id) || is_string($id)) && preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $id) === 1
            && (int) $id <= 2147483647;
    }
}

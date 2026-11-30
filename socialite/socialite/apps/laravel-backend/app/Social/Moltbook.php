<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Support\Facades\Validator;

class Moltbook extends DirectChannel implements Comments, MarkdownPublisher
{
    private const API = 'https://www.moltbook.com/api/v1/';

    public function name(): string
    {
        return 'Moltbook';
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function fields(): array
    {
        return [['key' => 'apiKey', 'label' => 'Claimed agent API key', 'type' => 'password', 'validation' => '/^moltbook_[a-zA-Z0-9_-]+$/']];
    }

    public function rules(): array
    {
        return ['apiKey' => ['required', 'string', 'max:512', 'regex:/\Amoltbook_[a-zA-Z0-9_-]+\z/']];
    }

    public function connect(array $credentials): array
    {
        $key = $credentials['apiKey'];
        $client = $this->client()->withToken($key);
        $status = $client->get(self::API.'agents/status');
        if (! $status->successful() || $status->json('status') !== 'claimed') {
            throw new PublishException('Use the API key of a claimed Moltbook agent.', retryable: false);
        }
        $profile = $client->get(self::API.'agents/me');
        $id = $profile->json('agent.id');
        $name = $profile->json('agent.name');
        if (! $profile->successful() || $profile->json('success') !== true || ! $this->validId($id) || ! is_string($name) || $name === '') {
            throw new PublishException('Moltbook did not return the authorized agent.', retryable: false);
        }

        return ['account_id' => $id, 'handle' => $name, 'access_token' => $key];
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.title' => ['nullable', 'string', 'max:300'],
            'settings.submolt' => ['nullable', 'string', 'regex:/\A[a-z0-9_-]{1,50}\z/i'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return null;
    }

    public function publish(Post $post): array
    {
        $settings = $post->provider_settings ?? [];
        $client = $this->client()->withToken($this->token($post));
        $response = $this->write($post, fn () => $client->post(self::API.'posts', [
            'submolt_name' => $settings['submolt'] ?? 'general',
            'title' => $settings['title'] ?? mb_substr(trim(preg_replace('/\s+/u', ' ', $post->content)), 0, 100),
            'content' => $post->content,
        ]));
        if ($response->json('verification_required') === true || $response->json('post.verification_status') === 'pending'
            || $response->json('post.verification') !== null || $response->json('verification') !== null) {
            throw new PublishException('Moltbook requires verification before this post can go live. Check the agent on Moltbook.', retryable: false);
        }
        $id = $response->json('post.id');
        if ($response->json('success') !== true || ! $this->validId($id)) {
            throw new PublishException('Moltbook did not return a usable post receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://www.moltbook.com/post/'.$id];
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS comments on the post and nests each later comment under the previous one.
        if (! $this->validId($rootId) || ($previousId !== null && ! $this->validCommentId($previousId)) || $post->attachments->isNotEmpty()) {
            throw new PublishException('Moltbook comments are text only and need a published post.', retryable: false);
        }
        $client = $this->client()->withToken($this->token($post));
        $response = $this->write($post, fn () => $client->post(self::API.'posts/'.$rootId.'/comments', [
            'content' => $post->content, ...($previousId !== null ? ['parent_id' => $previousId] : []),
        ]));
        if ($response->json('verification_required') === true || $response->json('comment.verification_status') === 'pending'
            || $response->json('comment.verification') !== null || $response->json('verification') !== null) {
            throw new PublishException('Moltbook requires verification before this comment can go live. Check the agent on Moltbook.', retryable: false);
        }
        $id = $response->json('comment.id');
        if (is_int($id)) {
            $id = (string) $id;
        }
        if ($response->json('success') !== true || ! $this->validCommentId($id)) {
            throw new PublishException('Moltbook did not return a usable comment receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://www.moltbook.com/post/'.$rootId];
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function validCommentId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id) === 1;
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $id) === 1;
    }
}

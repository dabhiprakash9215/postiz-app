<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\Response;

class Kick extends OAuthChannel implements Comments
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const API = 'https://api.kick.com/public/v1/';
    private const MESSAGE_ID = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i';

    public function name(): string
    {
        return 'Kick';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.kick_client_id') && (bool) config('postiz.kick_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://id.kick.com/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => config('postiz.kick_client_id'),
            'redirect_uri' => $this->oauthCallback('kick'), 'scope' => 'channel:read chat:write',
            'state' => $state, 'code_challenge' => $this->pkceChallenge('kick', $state), 'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'],
            'redirect_uri' => $this->oauthCallback('kick'), 'code_verifier' => $this->pkceVerifier('kick', $credentials['state']),
        ]));
        $profile = $this->client()->withToken($session['access_token'])->get(self::API.'channels');
        $id = $profile->json('data.0.broadcaster_user_id');
        $slug = $profile->json('data.0.slug');
        if (! $profile->successful() || ! is_int($id) || $id < 1 || ! is_string($slug) || ! preg_match('/\A[a-z0-9_-]{1,25}\z/i', $slug)) {
            throw new PublishException('Kick did not return the authorized channel.', retryable: false);
        }

        return ['account_id' => (string) $id, 'handle' => $slug] + $session + ['refresh_token' => null];
    }

    public function publish(Post $post): array
    {
        return $this->send($post, null);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS replies to the previous comment, or to the post for the first one.
        $replyTo = $previousId ?? $rootId;
        if (! preg_match(self::MESSAGE_ID, $replyTo)) {
            throw new PublishException('Kick can only reply to a chat message.', retryable: false);
        }

        return $this->send($post, $replyTo);
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function send(Post $post, ?string $replyTo): array
    {
        $token = $this->refreshableToken($post, $this->renew(...));
        $response = $this->write($post, fn () => $this->client()->withToken($token)->post(self::API.'chat', [
            'type' => 'user', 'broadcaster_user_id' => (int) $post->connection->account_id, 'content' => $post->content,
        ] + ($replyTo ? ['reply_to_message_id' => $replyTo] : [])));
        if ($response->json('data.is_sent') === false) {
            $this->writeClaim($post)->update(['provider_write_started_at' => null]);
            throw new PublishException('Kick declined the chat message. Check channel chat permissions.', retryable: false);
        }
        $id = $response->json('data.message_id');
        if ($response->json('data.is_sent') !== true || ! is_string($id) || ! preg_match(self::MESSAGE_ID, $id)) {
            throw new PublishException('Kick did not confirm delivery of the chat message.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://kick.com/'.$post->connection->handle];
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $form): Response
    {
        return $this->client()->asForm()->post('https://id.kick.com/oauth/token', $form + [
            'client_id' => config('postiz.kick_client_id'), 'client_secret' => config('postiz.kick_secret'),
        ]);
    }
}

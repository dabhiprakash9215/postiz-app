<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class Twitch extends OAuthChannel implements Comments, PublishSettings
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const API = 'https://api.twitch.tv/helix/';
    private const IDENTITY = 'https://id.twitch.tv/oauth2/';
    private const SCOPES = ['user:write:chat', 'moderator:manage:announcements'];
    private const MESSAGE_ID = '/\A[a-zA-Z0-9_-]{1,128}\z/';

    public function name(): string
    {
        return 'Twitch';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.twitch_client_id') && (bool) config('postiz.twitch_client_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function authorizationUrl(string $state): string
    {
        return self::IDENTITY.'authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => config('postiz.twitch_client_id'), 'redirect_uri' => $this->oauthCallback('twitch'),
            'state' => $state, 'scope' => implode(' ', self::SCOPES),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'], 'redirect_uri' => $this->oauthCallback('twitch'),
        ]));
        $profile = $this->identity($session['access_token']);
        $id = $profile['user_id'] ?? null;
        $login = $profile['login'] ?? null;
        if (! is_string($id) || ! preg_match('/\A[1-9][0-9]{0,19}\z/', $id) || ! is_string($login) || ! preg_match('/\A[a-z0-9_]{1,25}\z/i', $login)) {
            throw new PublishException('Twitch did not confirm the signed-in channel and chat permissions.', retryable: false);
        }

        return ['account_id' => $id, 'handle' => $login] + $session + ['refresh_token' => null];
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.messageType' => ['nullable', 'in:message,announcement'],
            'settings.announcementColor' => ['nullable', 'in:primary,blue,green,orange,purple'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return null;
    }

    public function checkAuthorization(SocialConnection $channel): bool
    {
        return $this->validatedToken($channel) !== null;
    }

    public function inspectAuthorization(SocialConnection $channel): bool
    {
        return $channel->canPublish() && ($this->identity($channel->access_token)['user_id'] ?? null) === $channel->account_id;
    }

    public function publish(Post $post): array
    {
        return $this->send($post, null);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS replies to the previous comment, or to the post for the first one;
        // announcements cannot reply and an announcement receipt is not a message id.
        $replyTo = $previousId ?? $rootId;

        return $this->send($post, preg_match(self::MESSAGE_ID, $replyTo) ? $replyTo : null);
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function send(Post $post, ?string $replyTo): array
    {
        $token = $this->validatedToken($post->connection);
        if ($token === null) {
            throw new PublishException('Reconnect Twitch and grant chat and announcement permissions.', retryable: false);
        }
        $client = $this->helix($token);
        $id = $post->connection->account_id;
        $url = 'https://www.twitch.tv/'.$post->connection->handle;
        $settings = $post->provider_settings ?? [];
        if (($settings['messageType'] ?? 'message') === 'announcement') {
            $response = $this->write($post, fn () => $client->withQueryParameters([
                'broadcaster_id' => $id, 'moderator_id' => $id,
            ])->post(self::API.'chat/announcements', [
                'message' => $post->content, 'color' => $settings['announcementColor'] ?? 'primary',
            ]));
            if ($response->status() !== 204) {
                throw new PublishException('Twitch did not confirm the announcement.', retryable: false);
            }

            return ['id' => 'announcement:'.$post->id, 'url' => $url];
        }

        $response = $this->write($post, fn () => $client->post(self::API.'chat/messages', [
            'broadcaster_id' => $id, 'sender_id' => $id, 'message' => $post->content,
        ] + ($replyTo ? ['reply_parent_message_id' => $replyTo] : [])));
        if ($response->json('data.0.is_sent') === false) {
            if ($response->json('data.0.drop_reason.code') === 'automod_held') {
                throw new PublishException('Twitch AutoMod is holding this message for review. Check the channel before sending it again.', retryable: false);
            }
            $this->writeClaim($post)->update(['provider_write_started_at' => null]);
            throw new PublishException('Twitch dropped the chat message. Check channel chat and moderation settings.', retryable: false);
        }
        $messageId = $response->json('data.0.message_id');
        if ($response->json('data.0.is_sent') !== true || ! is_string($messageId) || ! preg_match(self::MESSAGE_ID, $messageId)) {
            throw new PublishException('Twitch did not confirm delivery of the chat message.', retryable: false);
        }

        return ['id' => $messageId, 'url' => $url];
    }

    private function validatedToken(SocialConnection $channel): ?string
    {
        if (! $channel->canPublish()) {
            return null;
        }
        try {
            $token = $this->refreshableConnectionToken($channel, $this->renew(...));
        } catch (PublishException $exception) {
            if ($exception->retryable || ! $this->enabled()) {
                throw $exception;
            }
            $this->revoke($channel, $channel->access_token);

            return null;
        }
        $identity = $this->identity($token);
        if (($identity['user_id'] ?? null) !== $channel->account_id) {
            $this->revoke($channel, $token);

            return null;
        }

        return $token;
    }

    private function revoke(SocialConnection $channel, string $token): void
    {
        DB::transaction(function () use ($channel, $token): void {
            $current = SocialConnection::query()->lockForUpdate()->find($channel->id);
            if ($current?->credential_version === $channel->credential_version && $current?->access_token === $token) {
                $current->update([
                    'access_token' => null, 'refresh_token' => null, 'access_expires_at' => null,
                    'disabled' => true, 'credential_version' => (string) Str::uuid(),
                ]);
            }
        });
    }

    private function identity(string $token): ?array
    {
        $response = $this->client()->withToken($token, 'OAuth')->get(self::IDENTITY.'validate');
        if ($response->status() === 401) {
            return null;
        }
        $identity = $response->json();
        if (! $response->successful() || ! is_array($identity) || ! is_array($identity['scopes'] ?? null)) {
            throw new PublishException('Twitch could not validate the authorization. Try again later.');
        }
        if (($identity['client_id'] ?? null) !== config('postiz.twitch_client_id') || array_diff(self::SCOPES, $identity['scopes']) !== []) {
            return null;
        }

        return $identity;
    }

    private function helix(string $token): PendingRequest
    {
        return $this->client()->withToken($token)->withHeader('Client-Id', config('postiz.twitch_client_id'));
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $form): Response
    {
        return $this->client()->asForm()->post(self::IDENTITY.'token', $form + [
            'client_id' => config('postiz.twitch_client_id'), 'client_secret' => config('postiz.twitch_client_secret'),
        ]);
    }
}

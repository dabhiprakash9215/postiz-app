<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\Response;

abstract class OAuthChannel extends DirectChannel
{
    public const RENEW_REFRESH_TOKEN = 'refresh_token';
    public const RENEW_ACCESS_TOKEN = 'access_token';

    /**
     * The stored credential renew() spends: the refresh token, the still
     * valid long-lived access token, or null when the provider cannot renew.
     */
    protected const RENEWS_WITH = null;

    abstract public function authorizationUrl(string $state): string;

    /**
     * A long-lived access token can only be exchanged while it is valid, like
     * the Temporal refreshCron providers. A refresh token outlives its access
     * token, so those sessions are renewed when a post needs them.
     */
    public function needsProactiveRefresh(): bool
    {
        return static::RENEWS_WITH === self::RENEW_ACCESS_TOKEN && $this->enabled();
    }

    /**
     * Renews the session now when it expires within the window, under the
     * same lock and credential version checks as publishing. A
     * non-retryable PublishException means the stored credential was refused.
     */
    public function refreshCredentials(SocialConnection $channel, int $withinSeconds = 3600): bool
    {
        if (static::RENEWS_WITH === null) {
            return false;
        }
        $this->renewSession($channel, $this->renew(...), $withinSeconds, static::RENEWS_WITH === self::RENEW_REFRESH_TOKEN);

        return true;
    }

    /** Exchanges the stored credential named by RENEWS_WITH for a new session. */
    protected function renew(string $credential): array
    {
        throw new PublishException($this->name().' cannot renew its authorization. Reconnect the account.', retryable: false);
    }

    public function fields(): array
    {
        return [];
    }

    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:2048']];
    }

    protected function oauthCallback(string $provider): string
    {
        return rtrim((string) config('postiz.frontend_url'), '/').'/integrations/social/'.$provider;
    }

    protected function pkceVerifier(string $provider, string $state): string
    {
        return hash_hmac('sha256', 'postiz-'.$provider.'-pkce:'.$state, (string) config('app.key'));
    }

    protected function pkceChallenge(string $provider, string $state): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $this->pkceVerifier($provider, $state), true)), '+/', '-_'), '=');
    }

    protected function renewableToken(Post $post, callable $renew): string
    {
        return $this->renewSession($post->connection, $renew, 86400, false);
    }

    protected function refreshableToken(Post $post, callable $renew): string
    {
        return $this->refreshableConnectionToken($post->connection, $renew);
    }

    protected function refreshableConnectionToken(SocialConnection $channel, callable $renew): string
    {
        return $this->renewSession($channel, $renew, 60, true);
    }

    protected function tokenSession(Response $response): array
    {
        $token = $response->json('access_token');
        $expires = $response->json('expires_in');
        if (! $response->successful() || ! is_string($token) || $token === '' || ! is_numeric($expires) || $expires < 1) {
            throw new PublishException($this->name().' could not authorize this account. Reconnect it if the problem persists.',
                retryable: $response->serverError() || $response->status() === 429);
        }

        $session = ['access_token' => $token, 'access_expires_at' => now()->addSeconds(min((int) $expires, 5184000))];
        $refresh = $response->json('refresh_token');
        if (is_string($refresh) && $refresh !== '') {
            $session['refresh_token'] = $refresh;
        }

        return $session;
    }

    private function renewSession(SocialConnection $channel, callable $renew, int $withinSeconds, bool $useRefreshToken): string
    {
        if (! $this->enabled()) {
            throw new PublishException($this->name().' is unavailable in the server configuration.', retryable: false);
        }
        if (! $channel->canPublish()) {
            throw new PublishException('Reconnect the '.$this->name().' channel before publishing.', retryable: false);
        }
        if ($channel->access_expires_at?->gt(now()->addSeconds($withinSeconds))) {
            return $channel->access_token;
        }

        $renewed = Cache::lock('postiz:oauth-renewal:'.$channel->id, 30)->get(function () use ($channel, $renew, $withinSeconds, $useRefreshToken): string {
            $latest = SocialConnection::query()->findOrFail($channel->id);
            $this->verifyRenewalVersion($latest, $channel);
            if ($latest->access_expires_at?->gt(now()->addSeconds($withinSeconds))) {
                return $latest->access_token;
            }
            $credential = $useRefreshToken ? $latest->refresh_token : ($latest->access_expires_at?->isFuture() ? $latest->access_token : null);
            if (! $credential) {
                throw new PublishException($this->name().' authorization expired. Reconnect the account.', retryable: false, disconnect: true);
            }
            try {
                $session = $renew($credential);
            } catch (PublishException $refused) {
                // The provider refused the stored credential: only a reconnect helps.
                throw $refused->retryable ? $refused : new PublishException($refused->getMessage(), retryable: false, disconnect: true);
            }
            DB::transaction(function () use ($channel, $session): void {
                $latest = SocialConnection::query()->lockForUpdate()->findOrFail($channel->id);
                $this->verifyRenewalVersion($latest, $channel);
                $latest->update($session);
            });

            return $session['access_token'];
        });
        if (! is_string($renewed)) {
            throw new PublishException('Another job is refreshing the '.$this->name().' authorization.');
        }

        return $renewed;
    }

    private function verifyRenewalVersion(SocialConnection $latest, SocialConnection $channel): void
    {
        if (! $latest->canPublish() || $latest->credential_version !== $channel->credential_version) {
            throw new PublishException($this->name().' authorization changed. Retry with the current connection.', retryable: false);
        }
    }
}

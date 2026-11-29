<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\Response;

abstract class OAuthChannel extends DirectChannel
{
    abstract public function authorizationUrl(string $state): string;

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
                throw new PublishException($this->name().' authorization expired. Reconnect the account.', retryable: false);
            }
            $session = $renew($credential);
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

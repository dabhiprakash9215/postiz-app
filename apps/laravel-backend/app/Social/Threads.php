<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

class Threads extends OAuthChannel
{
    private const GRAPH = 'https://graph.threads.net/';

    public function name(): string
    {
        return 'Threads';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.threads_app_id') && (bool) config('postiz.threads_app_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.threads.net/oauth/authorize?'.http_build_query([
            'client_id' => config('postiz.threads_app_id'), 'redirect_uri' => $this->oauthCallback('threads'),
            'response_type' => 'code', 'state' => $state, 'scope' => 'threads_basic,threads_content_publish',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $secret = config('postiz.threads_app_secret');
        $short = $this->client()->asForm()->post(self::GRAPH.'oauth/access_token', [
            'grant_type' => 'authorization_code', 'code' => $credentials['code'], 'redirect_uri' => $this->oauthCallback('threads'),
            'client_id' => config('postiz.threads_app_id'), 'client_secret' => $secret,
        ]);
        $token = $short->json('access_token');
        if (! $short->successful() || ! is_string($token) || $token === '') {
            throw new PublishException('Threads could not exchange the authorization code. Reconnect the account.', retryable: false);
        }

        $session = $this->session($this->client()->get(self::GRAPH.'access_token', [
            'grant_type' => 'th_exchange_token', 'client_secret' => $secret, 'access_token' => $token,
        ]));
        $profile = $this->client()->withToken($session['access_token'])->get(self::GRAPH.'v1.0/me', ['fields' => 'id,username']);
        $id = $profile->json('id');
        $name = $profile->json('username');
        if (! $profile->successful() || ! is_string($id) || ! preg_match('/\A[0-9]{1,30}\z/', $id) || ! is_string($name)) {
            throw new PublishException('Threads did not return the authorized profile.', retryable: false);
        }

        return ['account_id' => $id, 'handle' => $name] + $session;
    }

    public function publish(Post $post): array
    {
        if ($post->attachments->isNotEmpty()) {
            throw new PublishException('This Threads channel supports text posts.', retryable: false);
        }

        $token = $this->token($post);
        $response = $this->write($post, fn () => $this->client()->withToken($token)->asForm()->post(self::GRAPH.'v1.0/me/threads', [
            'media_type' => 'TEXT', 'text' => $post->content, 'auto_publish_text' => 'true',
        ]));
        $id = $response->json('id');
        if (! is_string($id) || ! preg_match('/\A[0-9]{1,30}\z/', $id)) {
            throw new PublishException('Threads did not return a usable post receipt.', retryable: false);
        }

        $link = null;
        try {
            $receipt = $this->client()->withToken($token)->timeout(5)->get(self::GRAPH.'v1.0/'.$id, ['fields' => 'permalink']);
            $link = $receipt->successful() ? $receipt->json('permalink') : null;
        } catch (ConnectionException) {
            // The published ID is already confirmed. A permalink lookup does not change its state.
        }

        return ['id' => $id, 'url' => is_string($link) && strlen($link) <= 255 && preg_match('~\Ahttps://(?:www\.)?threads\.(?:com|net)/~', $link) ? $link : null];
    }

    protected function token(Post $post): string
    {
        return $this->renewableToken($post, fn (string $token) => $this->session($this->client()->get(self::GRAPH.'refresh_access_token', [
            'grant_type' => 'th_refresh_token', 'access_token' => $token,
        ])));
    }

    private function session(Response $response): array
    {
        $token = $response->json('access_token');
        $expires = $response->json('expires_in');
        if (! $response->successful() || ! is_string($token) || $token === '' || ! is_numeric($expires) || $expires <= 0) {
            throw new PublishException('Threads could not renew the authorization. Reconnect the account if the problem persists.', retryable: $response->serverError() || $response->status() === 429);
        }

        return ['access_token' => $token, 'access_expires_at' => now()->addSeconds(min((int) $expires, 5184000))];
    }

}

<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\Response;

class InstagramStandalone extends InstagramChannel
{
    protected const RENEWS_WITH = self::RENEW_ACCESS_TOKEN;

    private const API = 'https://graph.instagram.com/';

    public function name(): string
    {
        return 'Instagram (Standalone)';
    }

    public function enabled(): bool
    {
        return parent::enabled() && (bool) config('postiz.instagram_app_id') && (bool) config('postiz.instagram_app_secret')
            && preg_match('/\Av[0-9]{1,2}\.0\z/', (string) config('postiz.instagram_graph_version')) === 1;
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.instagram.com/oauth/authorize?'.http_build_query([
            'client_id' => config('postiz.instagram_app_id'), 'redirect_uri' => $this->oauthCallback('instagram-standalone'),
            'response_type' => 'code', 'state' => $state, 'enable_fb_login' => '0', 'scope' => 'instagram_business_basic,instagram_business_content_publish',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $secret = config('postiz.instagram_app_secret');
        $short = $this->client()->asMultipart()->post('https://api.instagram.com/oauth/access_token', [
            'grant_type' => 'authorization_code', 'code' => $credentials['code'], 'redirect_uri' => $this->oauthCallback('instagram-standalone'),
            'client_id' => config('postiz.instagram_app_id'), 'client_secret' => $secret,
        ]);
        $token = $short->json('data.0.access_token') ?? $short->json('access_token');
        if (! $short->successful() || ! is_string($token) || $token === '') {
            throw new PublishException('Instagram could not exchange the authorization code.', retryable: false);
        }
        // Meta may include granted permissions in the exchange. Reject an explicit partial grant.
        $permissions = $short->json('data.0.permissions') ?? $short->json('permissions');
        if (is_string($permissions)) {
            $permissions = preg_split('/[\s,]+/', $permissions, -1, PREG_SPLIT_NO_EMPTY);
        }
        if (is_array($permissions) && array_diff(['instagram_business_basic', 'instagram_business_content_publish'], $permissions)) {
            throw new PublishException('Instagram did not grant publishing permission.', retryable: false);
        }

        $session = $this->session($this->client()->get(self::API.'access_token', [
            'grant_type' => 'ig_exchange_token', 'client_secret' => $secret, 'access_token' => $token,
        ]));
        $profile = $this->client()->withToken($session['access_token'])->get($this->graph('me'), ['fields' => 'user_id,username']);
        $name = $profile->json('username');
        if (! $profile->successful() || ! is_string($name) || $name === '') {
            throw new PublishException('Instagram did not return the authorized professional profile.', retryable: false);
        }
        $id = $profile->json('user_id');

        return ['account_id' => $this->id(is_int($id) ? (string) $id : $id), 'handle' => $name] + $session;
    }

    protected function token(Post $post): string
    {
        return $this->renewableToken($post, $this->renew(...));
    }

    protected function graph(string $path): string
    {
        return self::API.config('postiz.instagram_graph_version').'/'.$path;
    }

    protected function renew(string $token): array
    {
        return $this->session($this->client()->get(self::API.'refresh_access_token', [
            'grant_type' => 'ig_refresh_token', 'access_token' => $token,
        ]));
    }

    private function session(Response $response): array
    {
        $token = $response->json('access_token');
        $expires = $response->json('expires_in');
        if (! $response->successful() || ! is_string($token) || $token === '' || ! is_numeric($expires) || $expires <= 0) {
            throw new PublishException('Instagram did not issue a long-lived token. Reconnect the account.', retryable: $response->serverError() || $response->status() === 429);
        }

        return ['access_token' => $token, 'access_expires_at' => now()->addSeconds(min((int) $expires, 5184000))];
    }
}

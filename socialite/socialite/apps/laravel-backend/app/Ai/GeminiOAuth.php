<?php

namespace App\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google OAuth 2.0 for web server apps (authorization code + PKCE) for the
 * Gemini API, plus the Google Cloud calls that check the user's quota
 * project. https://developers.google.com/identity/protocols/oauth2/web-server
 */
class GeminiOAuth
{
    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
    public const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
    public const PROJECTS_URL = 'https://cloudresourcemanager.googleapis.com/v1/projects';
    public const SERVICE_URL = 'https://serviceusage.googleapis.com/v1/projects/%s/services/generativelanguage.googleapis.com';

    // The scopes of the Gemini API OAuth guide (https://ai.google.dev/gemini-api/docs/oauth);
    // cloud-platform also lets the app list the user's projects and check the API is enabled.
    public const GEMINI_SCOPES = [
        'https://www.googleapis.com/auth/cloud-platform',
        'https://www.googleapis.com/auth/generative-language.retriever',
    ];
    public const IDENTITY_SCOPES = ['openid', 'email'];

    public const PROJECT_ID = '/\A[a-z][a-z0-9\-]{4,28}[a-z0-9]\z/';

    public function isConfigured(): bool
    {
        return (bool) (config('ai.gemini_client_id') && config('ai.gemini_client_secret') && $this->redirectUri() !== '');
    }

    public function redirectUri(): string
    {
        $configured = (string) config('ai.gemini_redirect_uri');
        if ($configured !== '') {
            return $configured;
        }
        $frontend = rtrim((string) (config('postiz.frontend_url') ?: config('app.url')), '/');

        return $frontend === '' ? '' : $frontend.'/integrations/gemini/callback';
    }

    /** @return array{url: string, verifier: string} */
    public function authorization(string $state, ?string $loginHint = null): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $query = http_build_query(array_filter([
            'client_id' => config('ai.gemini_client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', [...self::IDENTITY_SCOPES, ...self::GEMINI_SCOPES]),
            'access_type' => 'offline',
            // select_account lets the user pick (or switch) the Google account;
            // consent makes Google return a refresh token on reconnect.
            'prompt' => 'select_account consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'login_hint' => $loginHint,
        ]), '', '&', PHP_QUERY_RFC3986);

        return ['url' => self::AUTH_URL.'?'.$query, 'verifier' => $verifier];
    }

    /** @return array{access_token: string, refresh_token: ?string, expires_in: int, scope: string, sub: string, email: ?string} */
    public function exchange(string $code, string $verifier): array
    {
        $response = $this->call(fn () => Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('ai.gemini_client_id'),
            'client_secret' => config('ai.gemini_client_secret'),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ]));
        if (! $response->successful() || ! $response->json('access_token')) {
            throw new GeminiError(GeminiError::INVALID_CREDENTIALS, 'Google did not accept the authorization code: '.GeminiError::sanitize((string) $response->json('error_description', $response->json('error', 'unknown error'))));
        }
        $tokens = $response->json();
        $profile = $this->call(fn () => Http::withToken($tokens['access_token'])->timeout(15)->get(self::USERINFO_URL));
        if (! $profile->successful() || ! $profile->json('sub')) {
            throw new GeminiError(GeminiError::PROVIDER_UNAVAILABLE, 'Google did not return the account profile.');
        }

        return [
            'access_token' => (string) $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? null,
            'expires_in' => (int) ($tokens['expires_in'] ?? 3600),
            'scope' => (string) ($tokens['scope'] ?? ''),
            'sub' => (string) $profile->json('sub'),
            'email' => $profile->json('email_verified', true) ? $profile->json('email') : null,
        ];
    }

    /**
     * @return array{access_token: string, refresh_token: ?string, expires_in: int, scope: ?string}
     *
     * @throws GeminiError EXPIRED when the grant was revoked or expired
     */
    public function refresh(#[\SensitiveParameter] string $refreshToken): array
    {
        $response = $this->call(fn () => Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'client_id' => config('ai.gemini_client_id'),
            'client_secret' => config('ai.gemini_client_secret'),
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ]));
        if ($response->status() === 400 || $response->status() === 401) {
            throw GeminiError::of(GeminiError::EXPIRED, (string) $response->json('error'));
        }
        if (! $response->successful() || ! $response->json('access_token')) {
            throw GeminiError::of(GeminiError::PROVIDER_UNAVAILABLE);
        }

        return [
            'access_token' => (string) $response->json('access_token'),
            // Google may rotate the refresh token; otherwise the old one stays valid.
            'refresh_token' => $response->json('refresh_token'),
            'expires_in' => (int) $response->json('expires_in', 3600),
            'scope' => $response->json('scope'),
        ];
    }

    /** Best effort: the connection is removed locally either way. */
    public function revoke(#[\SensitiveParameter] string $token): bool
    {
        try {
            return Http::asForm()->timeout(10)->post(self::REVOKE_URL, ['token' => $token])->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<array{id: string, name: string}> active projects the user can see */
    public function projects(#[\SensitiveParameter] string $accessToken): array
    {
        $response = $this->call(fn () => Http::withToken($accessToken)->timeout(20)->get(self::PROJECTS_URL, [
            'filter' => 'lifecycleState:ACTIVE', 'pageSize' => 200,
        ]));
        if (! $response->successful()) {
            // Listing is a convenience; the user can still type a project id.
            return [];
        }

        return collect((array) $response->json('projects', []))
            ->filter(fn ($project) => is_array($project) && isset($project['projectId']))
            ->map(fn (array $project) => ['id' => (string) $project['projectId'], 'name' => (string) ($project['name'] ?? $project['projectId'])])
            ->sortBy('name')->values()->all();
    }

    /**
     * Whether the Generative Language API is enabled on the project. Null when
     * the user may not read the project's services (the generation test then decides).
     */
    public function apiEnabled(#[\SensitiveParameter] string $accessToken, string $projectId): ?bool
    {
        if (! preg_match(self::PROJECT_ID, $projectId)) {
            throw new RuntimeException('Invalid Google Cloud project id.');
        }
        $response = $this->call(fn () => Http::withToken($accessToken)->withHeaders(['x-goog-user-project' => $projectId])
            ->timeout(20)->get(sprintf(self::SERVICE_URL, rawurlencode($projectId))));
        if (! $response->successful()) {
            return null;
        }

        return $response->json('state') === 'ENABLED';
    }

    private function call(callable $call): \Illuminate\Http\Client\Response
    {
        try {
            return $call();
        } catch (ConnectionException $exception) {
            throw new GeminiError(GeminiError::NETWORK, '', true, 0, GeminiError::sanitize($exception->getMessage()));
        }
    }
}

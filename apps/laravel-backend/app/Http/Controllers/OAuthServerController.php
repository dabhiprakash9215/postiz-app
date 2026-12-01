<?php

namespace App\Http\Controllers;

use App\Models\OAuthApp;
use App\Models\OAuthAuthorization;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class OAuthServerController
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_name' => ['required', 'string', 'max:120'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:10'],
            'redirect_uris.*' => ['required', 'url', 'max:512'],
        ]);

        $org = Organization::query()->first();
        abort_unless($org !== null, 503, 'Workspace is not initialized yet.');

        $clientId = 'postiz_dyn_'.Str::random(24);
        $plainSecret = 'postiz_secret_'.Str::random(40);
        OAuthApp::query()->create([
            'organization_id' => $org->id,
            'name' => $data['client_name'],
            'client_id' => $clientId,
            'client_secret_hash' => hash('sha256', $plainSecret),
            'redirect_uris' => array_values($data['redirect_uris']),
            'is_dynamic' => true,
        ]);

        return response()->json([
            'client_id' => $clientId,
            'client_secret' => $plainSecret,
            'client_name' => $data['client_name'],
            'redirect_uris' => array_values($data['redirect_uris']),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
        ], 201);
    }

    public function authorize(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:120'],
            'redirect_uri' => ['required', 'url', 'max:512'],
            'response_type' => ['required', 'in:code'],
            'scope' => ['nullable', 'string', 'max:512'],
            'state' => ['nullable', 'string', 'max:512'],
            'code_challenge' => ['nullable', 'string', 'max:256'],
            'code_challenge_method' => ['nullable', 'in:S256,plain'],
        ]);

        $app = $this->validateAppRequest($data['client_id'], $data['redirect_uri']);

        return response()->json([
            'app' => [
                'id' => $app->id,
                'name' => $app->name,
                'description' => $app->description,
                'picture' => $app->picture,
                'clientId' => $app->client_id,
            ],
            'scopes' => array_values(array_filter(explode(' ', (string) ($data['scope'] ?? 'read write')))),
            'redirectUri' => $data['redirect_uri'],
            'state' => $data['state'] ?? null,
        ]);
    }

    public function authorizeSelfHosted(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:120'],
            'redirect_uri' => ['required', 'url', 'max:512'],
            'code_challenge' => ['nullable', 'string', 'max:256'],
            'code_challenge_method' => ['nullable', 'in:S256,plain'],
            'scope' => ['nullable', 'string', 'max:512'],
            'state' => ['nullable', 'string', 'max:512'],
        ]);

        $app = $this->validateAppRequest($data['client_id'], $data['redirect_uri']);
        $user = User::query()->whereHas('memberships', static fn ($q) => $q->where('organization_id', $app->organization_id))->first();
        abort_unless($user !== null, 404, 'Organization owner not found');

        $code = 'pzc_'.Str::random(40);
        Cache::put('postiz:oauth:code:'.$code, [
            'app_id' => $app->id,
            'organization_id' => $app->organization_id,
            'user_id' => $user->id,
            'redirect_uri' => $data['redirect_uri'],
            'scopes' => array_values(array_filter(explode(' ', (string) ($data['scope'] ?? 'read write')))),
            'code_challenge' => $data['code_challenge'] ?? null,
            'code_challenge_method' => $data['code_challenge_method'] ?? 'S256',
        ], now()->addMinutes(10));

        return response()->json([
            'code' => $code,
            'state' => $data['state'] ?? null,
            'redirectUri' => $this->appendQuery($data['redirect_uri'], array_filter([
                'code' => $code,
                'state' => $data['state'] ?? null,
            ])),
        ]);
    }

    public function approveOrDeny(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:120'],
            'redirect_uri' => ['required', 'url', 'max:512'],
            'approve' => ['required', 'boolean'],
            'scope' => ['nullable', 'string', 'max:512'],
            'state' => ['nullable', 'string', 'max:512'],
            'code_challenge' => ['nullable', 'string', 'max:256'],
            'code_challenge_method' => ['nullable', 'in:S256,plain'],
        ]);

        $app = $this->validateAppRequest($data['client_id'], $data['redirect_uri']);
        if (! $data['approve']) {
            return response()->json([
                'redirectUri' => $this->appendQuery($data['redirect_uri'], array_filter([
                    'error' => 'access_denied',
                    'state' => $data['state'] ?? null,
                ])),
            ]);
        }

        $code = 'pzc_'.Str::random(40);
        Cache::put('postiz:oauth:code:'.$code, [
            'app_id' => $app->id,
            'organization_id' => $request->attributes->get('organization')->id,
            'user_id' => $request->user()->id,
            'redirect_uri' => $data['redirect_uri'],
            'scopes' => array_values(array_filter(explode(' ', (string) ($data['scope'] ?? 'read write')))),
            'code_challenge' => $data['code_challenge'] ?? null,
            'code_challenge_method' => $data['code_challenge_method'] ?? 'S256',
        ], now()->addMinutes(10));

        return response()->json([
            'code' => $code,
            'redirectUri' => $this->appendQuery($data['redirect_uri'], array_filter([
                'code' => $code,
                'state' => $data['state'] ?? null,
            ])),
        ]);
    }

    public function token(Request $request): JsonResponse
    {
        $data = $request->validate([
            'grant_type' => ['required', 'in:authorization_code,refresh_token'],
            'client_id' => ['required', 'string', 'max:120'],
            'client_secret' => ['nullable', 'string', 'max:256'],
            'code' => ['required_if:grant_type,authorization_code', 'nullable', 'string', 'max:256'],
            'redirect_uri' => ['nullable', 'url', 'max:512'],
            'code_verifier' => ['nullable', 'string', 'max:256'],
            'refresh_token' => ['required_if:grant_type,refresh_token', 'nullable', 'string', 'max:256'],
        ]);

        $app = OAuthApp::query()->where('client_id', $data['client_id'])->first();
        abort_unless($app !== null, 401, 'Invalid client_id');
        if (! empty($data['client_secret'])) {
            abort_unless(hash_equals($app->client_secret_hash, hash('sha256', $data['client_secret'])), 401, 'Invalid client_secret');
        }

        if ($data['grant_type'] === 'authorization_code') {
            $grant = Cache::pull('postiz:oauth:code:'.$data['code']);
            abort_unless(is_array($grant) && $grant['app_id'] === $app->id, 400, 'Invalid or expired authorization code');
            if (! empty($data['redirect_uri'])) {
                abort_unless($grant['redirect_uri'] === $data['redirect_uri'], 400, 'Redirect URI mismatch');
            }
            if (! empty($grant['code_challenge'])) {
                $verifier = (string) ($data['code_verifier'] ?? '');
                $expected = ($grant['code_challenge_method'] ?? 'S256') === 'S256'
                    ? rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')
                    : $verifier;
                abort_unless($verifier !== '' && hash_equals($grant['code_challenge'], $expected), 400, 'Invalid code_verifier');
            }

            $accessToken = 'pzo_'.Str::random(48);
            $refreshToken = 'pzr_'.Str::random(48);
            OAuthAuthorization::query()->create([
                'oauth_app_id' => $app->id,
                'organization_id' => $grant['organization_id'],
                'user_id' => $grant['user_id'],
                'scopes' => $grant['scopes'],
                'access_token_hash' => hash('sha256', $accessToken),
                'refresh_token_hash' => hash('sha256', $refreshToken),
                'expires_at' => now()->addDays(30),
            ]);

            return response()->json([
                'access_token' => $accessToken,
                'token_type' => 'Bearer',
                'expires_in' => 30 * 86400,
                'refresh_token' => $refreshToken,
                'scope' => implode(' ', $grant['scopes']),
            ]);
        }

        $auth = OAuthAuthorization::query()
            ->where('oauth_app_id', $app->id)
            ->where('refresh_token_hash', hash('sha256', (string) $data['refresh_token']))
            ->whereNull('revoked_at')
            ->first();
        abort_unless($auth !== null, 400, 'Invalid or revoked refresh_token');

        $accessToken = 'pzo_'.Str::random(48);
        $refreshToken = 'pzr_'.Str::random(48);
        $auth->update([
            'access_token_hash' => hash('sha256', $accessToken),
            'refresh_token_hash' => hash('sha256', $refreshToken),
            'expires_at' => now()->addDays(30),
        ]);

        return response()->json([
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => 30 * 86400,
            'refresh_token' => $refreshToken,
            'scope' => implode(' ', $auth->scopes ?? ['read', 'write']),
        ]);
    }

    public function userinfo(Request $request): JsonResponse
    {
        $header = (string) $request->header('Authorization');
        abort_unless(preg_match('/\A(?i:Bearer) (pzo_[A-Za-z0-9_-]{32,128})\z/', $header, $match), 401, 'Unauthorized');

        $auth = OAuthAuthorization::query()
            ->where('access_token_hash', hash('sha256', $match[1]))
            ->whereNull('revoked_at')
            ->with('user')
            ->first();
        abort_unless($auth && $auth->user && (! $auth->expires_at || $auth->expires_at->isFuture()), 401, 'Unauthorized');

        return response()->json([
            'sub' => $auth->user->id,
            'email' => $auth->user->email,
            'name' => $auth->user->name,
            'organizationId' => $auth->organization_id,
        ]);
    }

    public function hubspotCallback(): JsonResponse
    {
        return response()->json(['status' => 'connected']);
    }

    private function validateAppRequest(string $clientId, string $redirectUri): OAuthApp
    {
        $app = OAuthApp::query()->where('client_id', $clientId)->first();
        abort_unless($app !== null, 404, 'OAuth application not found');
        abort_unless(in_array($redirectUri, $app->redirect_uris ?? [], true), 400, 'Invalid redirect_uri');

        return $app;
    }

    private function appendQuery(string $url, array $params): string
    {
        if ($params === []) {
            return $url;
        }

        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query($params);
    }
}

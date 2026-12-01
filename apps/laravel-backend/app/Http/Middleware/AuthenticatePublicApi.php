<?php

namespace App\Http\Middleware;

use App\Models\OAuthAuthorization;
use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePublicApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization');
        if (preg_match('/\A(?:(?i:Bearer) )?(pza_[a-f0-9]{64})\z/', $header, $match)) {
            $organization = Organization::query()->where('api_key_hash', hash('sha256', $match[1]))->first();
            if (! $organization) {
                return response()->json(['msg' => 'Invalid or missing API key'], 401);
            }
            if ($request->header('x-postiz-org') || $request->header('x-postiz-include-deleted')) {
                return response()->json(['msg' => 'This key is scoped to its organization'], 403);
            }

            $request->attributes->set('organization', $organization);

            return $next($request);
        }

        if (preg_match('/\A(?i:Bearer) (pzo_[A-Za-z0-9_-]{32,128})\z/', $header, $match)) {
            $auth = OAuthAuthorization::query()
                ->where('access_token_hash', hash('sha256', $match[1]))
                ->whereNull('revoked_at')
                ->with('organization')
                ->first();
            if (! $auth || ! $auth->organization || ($auth->expires_at && $auth->expires_at->isPast())) {
                return response()->json(['msg' => 'Invalid or expired OAuth token'], 401);
            }
            $request->attributes->set('organization', $auth->organization);
            $request->attributes->set('oauth_user_id', $auth->user_id);

            return $next($request);
        }

        return response()->json(['msg' => 'Invalid or missing API key'], 401);
    }
}

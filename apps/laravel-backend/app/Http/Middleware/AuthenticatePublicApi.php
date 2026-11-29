<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePublicApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = (string) $request->header('Authorization');
        if (! preg_match('/\A(?:(?i:Bearer) )?(pza_[a-f0-9]{64})\z/', $header, $match)) {
            return response()->json(['msg' => 'Invalid or missing API key'], 401);
        }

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
}

<?php

namespace App\Http\Middleware;

use App\Auth\AuthCookies;
use App\Auth\SessionTokens;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDashboard
{
    public function __construct(private AuthCookies $cookies, private SessionTokens $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->cookies->token($request);
        $user = $token ? $this->sessions->resolve($token) : null;

        if (! $user) {
            $response = response()->json(['message' => 'Unauthorized'], 401);

            return $this->cookies->clear($response, 'auth', 'showorg', 'impersonate');
        }

        $request->setUserResolver(static fn () => $user);

        return $next($request);
    }
}

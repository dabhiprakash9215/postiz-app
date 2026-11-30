<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRequestOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $origin = $request->header('Origin');
        $allowed = [$request->getSchemeAndHttpHost(), rtrim((string) config('postiz.frontend_url'), '/')];
        $foreign = $origin === null
            ? $request->header('Sec-Fetch-Site') === 'cross-site'
            : ! in_array($origin, array_filter($allowed), true);

        return $foreign ? response()->json(['message' => 'Forbidden'], 403) : $next($request);
    }
}

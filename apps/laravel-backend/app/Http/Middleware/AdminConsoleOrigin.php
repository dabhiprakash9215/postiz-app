<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminConsoleOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->header('Origin');
        $allowed = rtrim((string) (config('postiz.admin_url') ?: $request->getSchemeAndHttpHost()), '/');
        $valid = $request->isMethodSafe() || ($origin === $allowed && $request->header('Sec-Fetch-Site') !== 'cross-site');
        $response = $valid ? $next($request) : response()->json(['message' => 'Invalid admin request origin.'], 403);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}

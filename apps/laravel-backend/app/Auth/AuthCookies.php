<?php

namespace App\Auth;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

class AuthCookies
{
    public function token(Request $request): ?string
    {
        $value = $request->header('auth') ?: $request->cookie('auth');

        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) ? $value : null;
    }

    public function set(Response $response, string $name, string $value): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->setCookie($this->cookie($name, $value, now()->addYear()));

        if (config('postiz.legacy_auth_headers')) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    public function clear(Response $response, string ...$names): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        foreach ($names as $name) {
            $response->headers->setCookie($this->cookie($name, '', now()->subDay()));
        }

        return $response;
    }

    private function cookie(string $name, string $value, \DateTimeInterface $expiry): Cookie
    {
        return Cookie::create(
            name: $name,
            value: $value,
            expire: $expiry,
            domain: config('postiz.cookie_domain'),
            secure: (bool) config('postiz.secure_cookies'),
            sameSite: Cookie::SAMESITE_LAX,
        );
    }
}

<?php

namespace App\Operations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class ReleaseVerification
{
    public function check(): array
    {
        $api = $this->origin(config('app.url'));
        $frontend = $this->origin(config('postiz.frontend_url') ?: config('app.url'));
        if (! $api || ! $frontend) {
            return ['ok' => false, 'error' => 'APP_URL and FRONTEND_URL must be HTTPS origins. Local HTTP is available for loopback only.'];
        }

        $checks = [
            'api_health' => $this->probe('GET', $api.'/api/health', ['Accept' => 'application/json'],
                fn (Response $response) => $response->json('status') === 'ok'),
            'api_ready' => $this->probe('GET', $api.'/api/ready', ['Accept' => 'application/json'],
                fn (Response $response) => $response->json('status') === 'ready'),
            'dashboard_login' => $this->probe('GET', $frontend.'/auth/login', ['Accept' => 'text/html'],
                fn (Response $response) => str_starts_with(strtolower($response->header('Content-Type')), 'text/html')),
        ];
        if ($api !== $frontend) {
            $checks['login_cors'] = $this->probe('OPTIONS', $api.'/api/auth/login', [
                'Origin' => $frontend, 'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'content-type',
            ], fn (Response $response) => $response->header('Access-Control-Allow-Origin') === $frontend
                && strtolower($response->header('Access-Control-Allow-Credentials')) === 'true'
                && in_array('post', $this->headerValues($response, 'Access-Control-Allow-Methods'), true)
                && in_array('content-type', $this->headerValues($response, 'Access-Control-Allow-Headers'), true));
        }

        return ['ok' => ! in_array(false, array_column($checks, 'ok'), true), 'checks' => $checks];
    }

    private function probe(string $method, string $url, array $headers, callable $validate): array
    {
        try {
            $response = Http::withoutRedirecting()->connectTimeout(4)->timeout(10)
                ->withHeaders($headers)->send($method, $url);

            return ['ok' => $response->successful() && $validate($response), 'httpStatus' => $response->status()];
        } catch (ConnectionException) {
            return ['ok' => false, 'httpStatus' => null];
        }
    }

    private function headerValues(Response $response, string $header): array
    {
        return array_map('trim', explode(',', strtolower($response->header($header))));
    }

    private function origin(?string $url): ?string
    {
        $url = rtrim($url ?? '', '/');
        $parts = parse_url($url);
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! isset($parts['host']) || isset($parts['path'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $loopback = app()->environment('local', 'testing') && in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true);

        return $parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && $loopback) ? $url : null;
    }
}

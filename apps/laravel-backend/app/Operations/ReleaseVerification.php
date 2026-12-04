<?php

namespace App\Operations;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PDOException;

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

    public function checkAdmin(bool $configOnly): array
    {
        $origin = $this->origin(config('postiz.admin_url'));
        $secureOrigin = $origin !== null && str_starts_with($origin, 'https://');
        $mailer = (string) config('mail.default');
        $transport = config("mail.mailers.$mailer.transport");
        $checks = [
            'production_environment' => ['ok' => app()->isProduction() && ! config('app.debug')],
            'admin_https_origin' => ['ok' => $secureOrigin],
            'application_key' => ['ok' => filled(config('app.key'))],
            'mail_transport_configured' => ['ok' => is_string($transport) && ! in_array($transport, ['', 'log', 'array'], true)],
        ];

        try {
            $tables = [
                'users', 'admin_console_sessions', 'admin_console_settings', 'admin_console_audit',
                'admin_console_invitations', 'admin_console_digests', 'admin_console_challenges',
                'posts', 'scheduled_publish_jobs', 'orchestrator_jobs', 'publish_scheduler_activity',
                'orchestrator_activity', 'social_connections', 'subscriptions', 'billing_plans',
                'razorpay_orders', 'razorpay_payment_events',
                'admin_cron_tasks', 'admin_cron_runs', 'admin_cron_workers', 'admin_cron_run_logs',
            ];
            $missing = array_values(array_filter($tables, fn (string $table) => ! Schema::hasTable($table)));
            $checks['database_schema'] = ['ok' => $missing === []];
            if ($missing !== []) {
                $checks['database_schema']['missing_tables'] = $missing;
            }
            $checks['active_local_super_admin'] = ['ok' => $checks['database_schema']['ok']
                && User::query()->where('activated', true)->where('is_super_admin', true)
                    ->where('provider_name', 'LOCAL')->whereNotNull('password')->where('password', '<>', '')->exists()];
        } catch (PDOException) {
            $checks['database_schema'] = ['ok' => false, 'reason' => 'Database connection or schema query failed.'];
            $checks['active_local_super_admin'] = ['ok' => false, 'reason' => 'Database checks must pass first.'];
        }

        if (! $configOnly && $secureOrigin) {
            $checks['admin_login_page'] = $this->probe('GET', $origin.'/login', ['Accept' => 'text/html'],
                fn (Response $response) => str_starts_with(strtolower($response->header('Content-Type')), 'text/html')
                    && str_contains($response->header('Content-Security-Policy'), "frame-ancestors 'none'")
                    && strtolower($response->header('X-Content-Type-Options')) === 'nosniff');
            $checks['admin_session_proxy'] = $this->probe('GET', $origin.'/api/console/session', ['Accept' => 'application/json'],
                fn (Response $response) => $response->json('message') === 'Your admin session has expired.'
                    && in_array('no-store', $this->headerValues($response, 'Cache-Control'), true), 401);
        }

        return [
            'ok' => ! in_array(false, array_column($checks, 'ok'), true),
            'scope' => $configOnly ? 'configuration_only' : 'configuration_and_proxy',
            'checks' => $checks,
            'stripe_key_configured' => filled(config('postiz.stripe_secret_key')),
        ];
    }

    private function probe(string $method, string $url, array $headers, callable $validate, ?int $expectedStatus = null): array
    {
        try {
            $response = Http::withoutRedirecting()->connectTimeout(4)->timeout(10)
                ->withHeaders($headers)->send($method, $url);

            $statusMatches = $expectedStatus === null ? $response->successful() : $response->status() === $expectedStatus;

            return ['ok' => $statusMatches && $validate($response), 'httpStatus' => $response->status()];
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

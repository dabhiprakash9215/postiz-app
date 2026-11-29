<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ReleaseVerificationTest extends TestCase
{
    use DatabaseTransactions;

    private const API = 'https://api.staging.example.test';
    private const FRONTEND = 'https://staging.example.test';

    public function test_preflight_probes_both_origins_without_publishing_or_requiring_cron(): void
    {
        $this->configureEndpoints();
        $this->fakeEndpoints();
        $jobs = DB::table('scheduled_publish_jobs')->count();

        $this->assertSame(0, Artisan::call('postiz:verify-release', ['--before-cron' => true]));
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($report['ok']);
        $this->assertSame(['ok' => true, 'httpStatus' => 204], $report['checks']['login_cors']);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => $request->method() === 'OPTIONS'
            && $request->url() === self::API.'/api/auth/login'
            && $request->hasHeader('Origin', self::FRONTEND)
            && ! $request->hasHeader('Authorization'));
        $this->assertDatabaseCount('scheduled_publish_jobs', $jobs);
    }

    public function test_fails_if_an_endpoint_redirects_or_cors_rejects_credentials(): void
    {
        $this->configureEndpoints();
        $this->fakeEndpoints(302, false);

        $this->assertSame(1, Artisan::call('postiz:verify-release', ['--before-cron' => true]));
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($report['ok']);
        $this->assertSame(['ok' => false, 'httpStatus' => 302], $report['checks']['dashboard_login']);
        $this->assertSame(['ok' => false, 'httpStatus' => 204], $report['checks']['login_cors']);
    }

    public function test_scheduler_status_controls_the_post_cutover_exit_code(): void
    {
        $this->configureEndpoints();
        $this->fakeEndpoints();
        $this->freezeSecond();
        $heartbeat = DB::table('publish_scheduler_activity')->where('id', 1);
        $heartbeat->update(['last_finished_at' => now()->subMinutes(3)]);

        $this->assertSame(1, Artisan::call('postiz:verify-release', ['--stale-minutes' => 2]));
        $this->assertStringContainsString('"staleCron":true', Artisan::output());

        $heartbeat->update(['last_finished_at' => now()]);
        $this->assertSame(0, Artisan::call('postiz:verify-release', ['--stale-minutes' => 2]));
        $this->assertStringContainsString('"staleCron":false', Artisan::output());
    }

    private function configureEndpoints(): void
    {
        config(['app.url' => self::API, 'postiz.frontend_url' => self::FRONTEND]);
    }

    private function fakeEndpoints(int $frontendStatus = 200, bool $allowCredentials = true): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::API.'/api/health' => Http::response(['status' => 'ok']),
            self::API.'/api/ready' => Http::response(['status' => 'ready']),
            self::FRONTEND.'/auth/login' => Http::response('<html>Sign in</html>', $frontendStatus, ['Content-Type' => 'text/html; charset=utf-8']),
            self::API.'/api/auth/login' => Http::response('', 204, [
                'Access-Control-Allow-Origin' => self::FRONTEND,
                'Access-Control-Allow-Credentials' => $allowCredentials ? 'true' : 'false',
                'Access-Control-Allow-Methods' => 'POST',
                'Access-Control-Allow-Headers' => 'content-type',
            ]),
        ]);
    }
}

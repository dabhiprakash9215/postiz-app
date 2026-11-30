<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\SocialConnection;
use App\Social\DirectChannels;
use App\Social\PublishException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class CredentialRefreshTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://api.x.com/2/oauth2/token';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.x_oauth_client_id' => 'x-id', 'postiz.x_oauth_client_secret' => 'x-secret',
            'postiz.threads_app_id' => 'threads-app', 'postiz.threads_app_secret' => 'threads-secret',
        ]);
    }

    public function test_a_refresh_rotates_the_tokens_only_when_the_session_expires_within_the_window(): void
    {
        Http::fake([self::TOKEN => Http::response(['access_token' => 'x-new', 'refresh_token' => 'x-refresh-new', 'expires_in' => 7200])]);
        $channel = $this->channel('x', now()->addMinutes(30));
        $x = app(DirectChannels::class)->find('x');

        $this->assertTrue($x->refreshCredentials($channel->fresh(), 600), 'A session outside the window is kept.');
        Http::assertNothingSent();

        $this->assertTrue($x->refreshCredentials($channel->fresh(), 3600));
        $channel->refresh();
        $this->assertSame('x-new', $channel->access_token);
        $this->assertSame('x-refresh-new', $channel->refresh_token);
        $this->assertTrue($channel->access_expires_at->equalTo(now()->addSeconds(7200)));
        Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'x-refresh');
    }

    public function test_a_refused_refresh_token_is_permanent_and_keeps_the_stored_tokens(): void
    {
        Http::fake([self::TOKEN => Http::sequence()
            ->push(['error' => 'invalid_grant'], 400)
            ->push(['error' => 'temporarily_unavailable'], 503)]);
        $channel = $this->channel('x', now()->subMinute());
        $x = app(DirectChannels::class)->find('x');

        foreach ([false, true] as $retryable) {
            try {
                $x->refreshCredentials($channel->fresh());
                $this->fail('The refresh must fail.');
            } catch (PublishException $exception) {
                $this->assertSame($retryable, $exception->retryable);
            }
        }
        $this->assertSame('x-access', $channel->fresh()->access_token);
    }

    public function test_a_refresh_running_elsewhere_holds_the_channel_lock(): void
    {
        Http::fake();
        $channel = $this->channel('x', now()->subMinute());
        $lock = Cache::lock('postiz:oauth-renewal:'.$channel->id, 30);
        $this->assertTrue($lock->get());

        try {
            app(DirectChannels::class)->find('x')->refreshCredentials($channel->fresh());
            $this->fail('A locked channel cannot be refreshed twice.');
        } catch (PublishException $exception) {
            $this->assertTrue($exception->retryable);
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
    }

    public function test_a_reconnect_during_the_refresh_is_not_overwritten(): void
    {
        $channel = null;
        Http::fake([self::TOKEN => function () use (&$channel) {
            $channel->fresh()->update(['credential_version' => (string) Str::uuid(), 'access_token' => 'reconnected']);

            return Http::response(['access_token' => 'x-new', 'expires_in' => 7200]);
        }]);
        $channel = $this->channel('x', now()->subMinute());

        try {
            app(DirectChannels::class)->find('x')->refreshCredentials($channel->fresh());
            $this->fail('A changed connection is not refreshed.');
        } catch (PublishException $exception) {
            $this->assertFalse($exception->retryable);
        }
        $this->assertSame('reconnected', $channel->fresh()->access_token);
    }

    public function test_long_lived_access_tokens_are_renewed_ahead_and_other_providers_are_left_alone(): void
    {
        Http::fake(['https://graph.threads.net/refresh_access_token?*' => Http::response(['access_token' => 'threads-new', 'expires_in' => 5184000])]);
        $channels = app(DirectChannels::class);
        $this->assertTrue($channels->find('threads')->needsProactiveRefresh());
        $this->assertFalse($channels->find('x')->needsProactiveRefresh(), 'Refresh tokens are renewed when a post needs them.');
        $this->assertFalse($channels->find('discord')->needsProactiveRefresh());
        $this->assertFalse($channels->find('discord')->refreshCredentials($this->channel('discord', null)));
        config(['postiz.threads_app_secret' => null]);
        $this->assertFalse($channels->find('threads')->needsProactiveRefresh(), 'An unconfigured provider is skipped.');
        config(['postiz.threads_app_secret' => 'threads-secret']);

        $channel = $this->channel('threads', now()->addHours(2));
        $this->assertTrue($channels->find('threads')->refreshCredentials($channel, 86400));
        $this->assertSame('threads-new', $channel->fresh()->access_token);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://graph.threads.net/refresh_access_token?')
            && $request['grant_type'] === 'th_refresh_token' && $request['access_token'] === 'x-access');
    }

    private function channel(string $provider, $expiresAt): SocialConnection
    {
        $organization = Organization::create(['name' => 'Refreshing']);

        return SocialConnection::create([
            'organization_id' => $organization->id, 'provider' => $provider, 'account_id' => '42', 'handle' => 'fixture',
            'access_token' => 'x-access', 'refresh_token' => 'x-refresh', 'access_expires_at' => $expiresAt,
            'credential_version' => (string) Str::uuid(),
        ]);
    }
}

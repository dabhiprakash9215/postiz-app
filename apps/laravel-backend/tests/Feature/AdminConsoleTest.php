<?php

namespace Tests\Feature;

use App\Admin\CronRunOutput;
use App\Admin\CronTasks;
use App\Models\Organization;
use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Models\RazorpayOrder;
use App\Models\SocialConnection;
use App\Models\Subscription;
use App\Models\User;
use App\Operations\ReleaseVerification;
use Database\Seeders\BillingPlanSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;

class AdminConsoleTest extends TestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'http://127.0.0.1:4300';
    private const PASSWORD = 'sample-console-credentials';

    protected function setUp(): void
    {
        parent::setUp();
        config(['postiz.admin_url' => self::ORIGIN, 'postiz.admin_email_verification' => false, 'mail.default' => 'array']);
        $this->withCredentials();
        Http::preventStrayRequests();
    }

    public function test_super_admin_manages_an_allowlisted_cron_task_and_reads_its_run_history(): void
    {
        $this->freezeSecond();
        $key = 'admin-token-digest';
        $endpoint = '/api/console/cron/'.$key;
        $origin = ['Origin' => self::ORIGIN];
        $this->getJson('/api/console/cron')->assertUnauthorized();
        $admin = $this->account(true);
        $this->withUnencryptedCookie('socialite_console', $this->login($admin));
        app(CronTasks::class)->heartbeat('backend');

        $this->getJson('/api/console/cron')->assertOk()->assertJsonCount(13, 'items')
            ->assertJsonPath('items.0.workerOnline', true);
        $this->patchJson($endpoint, ['cadence' => '1m'], $origin)->assertUnprocessable();
        $this->patchJson($endpoint, ['cadence' => 'daily'], $origin)->assertOk();
        $this->postJson($endpoint.'/run')->assertForbidden();
        $this->postJson('/api/console/cron/unknown-command/run', [], $origin)->assertNotFound();
        $this->postJson('/api/console/cron/orchestrator-prune/run', [], $origin)->assertUnprocessable();
        $this->postJson($endpoint.'/run', [], $origin)->assertAccepted();
        $this->postJson($endpoint.'/run', [], $origin)->assertConflict();
        $this->deleteJson($endpoint.'/run', [], $origin)->assertOk();
        $this->postJson($endpoint.'/run', [], $origin)->assertAccepted();
        $this->patchJson($endpoint, ['enabled' => false], $origin)->assertOk();
        $this->postJson($endpoint.'/run', [], $origin)->assertConflict();
        $this->assertSame(0, Artisan::call('postiz:managed-cron', ['task' => $key, '--manual' => true]));
        $this->assertSame(0, DB::table('admin_cron_runs')->where('task', $key)->count());

        $this->patchJson($endpoint, ['enabled' => true], $origin)->assertOk();
        $this->postJson($endpoint.'/run', [], $origin)->assertAccepted();
        $this->assertSame(0, Artisan::call('postiz:managed-cron', ['task' => $key, '--manual' => true]));
        $this->assertSame(0, Artisan::call('postiz:managed-cron', ['task' => $key]));
        $this->getJson('/api/console/cron/runs?task='.$key)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.trigger', 'manual')->assertJsonPath('items.0.status', 'succeeded');
        $run = DB::table('admin_cron_runs')->where('task', $key)->first();
        $this->getJson('/api/console/cron/runs/'.$run->id.'/log')->assertOk()
            ->assertJsonPath('captured', true)->assertJsonPath('output', 'No OAuth expiry digest was sent.');
        $this->assertDatabaseHas('admin_cron_runs', ['task' => $key, 'requested_by' => $admin->id]);
        $this->assertDatabaseHas('admin_console_audit', ['actor_id' => $admin->id, 'action' => 'cron.run_requested', 'reason' => $key]);
    }

    public function test_cron_logs_preserve_safe_output_and_bound_private_failure_details(): void
    {
        $output = new CronRunOutput(new BufferedOutput);
        try {
            app(CronTasks::class)->run('backend-gmail', false, function () use ($output): int {
                $output->writeln('private-account@example.test: synced 5 messages');
                $output->writeln('Provider response contained private-data and token fields');
                $output->writeln(array_fill(0, 400, '{"sent":0,"retried":1,"failed":0}'));
                throw new \RuntimeException('private exception message');
            }, $output);
            $this->fail('The cron task failure should be propagated.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('private exception message', $exception->getMessage());
        }

        $run = DB::table('admin_cron_runs')->where('task', 'backend-gmail')->first();
        $endpoint = '/api/console/cron/runs/'.$run->id.'/log';
        $this->getJson($endpoint)->assertUnauthorized();
        $this->withUnencryptedCookie('socialite_console', $this->login($this->account(true)));
        $log = $this->getJson($endpoint)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('run.status', 'failed')->assertJsonPath('exceptionType', 'RuntimeException')
            ->assertJsonPath('withheldLines', 1)->assertJsonPath('truncated', true)->json('output');
        $this->assertStringContainsString('Gmail messages synced: 5', $log);
        $this->assertStringContainsString('sent: 0, retried: 1, failed: 0', $log);
        $this->assertStringNotContainsString('private', $log);
        $this->assertLessThanOrEqual(8192, strlen($log));
    }

    public function test_admin_release_requires_production_config_and_checks_the_proxied_session(): void
    {
        $this->account(true);
        $verification = app(ReleaseVerification::class);
        $this->assertFalse($verification->checkAdmin(true)['ok']);
        $this->app->instance('env', 'production');
        config([
            'app.debug' => false,
            'postiz.admin_url' => 'https://console.example.test',
            'mail.default' => 'smtp',
        ]);
        $preflight = $verification->checkAdmin(true);
        $this->assertTrue($preflight['ok']);
        $this->assertSame('configuration_only', $preflight['scope']);

        Http::fake([
            'https://console.example.test/login' => Http::response('<html></html>', 200, [
                'Content-Type' => 'text/html',
                'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'none'",
                'X-Content-Type-Options' => 'nosniff',
            ]),
            'https://console.example.test/api/console/session' => Http::sequence()
                ->push(['message' => 'Your admin session has expired.'], 401, ['Cache-Control' => 'no-store, private'])
                ->push('<html></html>', 200, ['Content-Type' => 'text/html']),
        ]);
        $this->assertTrue($verification->checkAdmin(false)['ok']);
        $failedProxy = $verification->checkAdmin(false);
        $this->assertFalse($failedProxy['ok']);
        $this->assertFalse($failedProxy['checks']['admin_session_proxy']['ok']);
    }

    public function test_console_requires_its_own_revocable_session_and_valid_origin(): void
    {
        $admin = $this->account(true);
        $ordinary = $this->account();
        $this->getJson('/api/console/dashboard')->assertUnauthorized();
        $this->postJson('/api/console/session', ['email' => $admin->email, 'password' => self::PASSWORD])->assertForbidden();
        $this->postJson('/api/console/session', ['email' => $ordinary->email, 'password' => self::PASSWORD], ['Origin' => self::ORIGIN])->assertUnauthorized();
        $token = $this->login($admin);
        $this->withUnencryptedCookie('socialite_console', $token)->getJson('/api/console/session', ['Cache-Control' => 'no-cache'])
            ->assertOk()->assertJsonPath('superAdmin', true)->assertHeader('Cache-Control', 'no-store, private');
        $this->deleteJson('/api/console/session', [], ['Origin' => self::ORIGIN])->assertNoContent();
        $this->getJson('/api/console/session')->assertUnauthorized();
    }

    public function test_console_lists_razorpay_payments_for_super_admins(): void
    {
        (new BillingPlanSeeder)->run();
        $workspace = Organization::query()->create(['name' => 'Razorpay workspace']);
        $order = RazorpayOrder::query()->create([
            'organization_id' => $workspace->id, 'plan_code' => 'socialite-199', 'mode' => 'test',
            'order_id' => 'order_console', 'payment_id' => 'pay_console', 'amount' => 19900, 'currency' => 'INR',
            'access_days' => 30, 'paid_at' => now(), 'access_until' => now()->addDays(30),
        ]);
        $order->events()->create(['type' => 'payment_captured', 'reference' => 'pay_console', 'source' => 'webhook']);

        $this->getJson('/api/console/billing/razorpay')->assertUnauthorized();
        $this->withUnencryptedCookie('socialite_console', $this->login($this->account(true)))
            ->getJson('/api/console/billing/razorpay')
            ->assertOk()
            ->assertJsonPath('items.0.workspace', 'Razorpay workspace')
            ->assertJsonPath('items.0.paymentId', 'pay_console')
            ->assertJsonPath('items.0.amount', 19900)
            ->assertJsonPath('items.0.mode', 'test')
            ->assertJsonPath('items.0.status', 'Captured');
        $this->getJson('/api/console/billing/razorpay/'.$order->id.'/events')->assertOk()
            ->assertJsonPath('items.0.source', 'webhook');
        $this->get('/api/console/billing/razorpay/'.$order->id.'/receipt')
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_razorpay_reports_share_filters_and_count_partial_and_full_refunds(): void
    {
        (new BillingPlanSeeder)->run();
        $admin = $this->account(true);
        $workspace = Organization::query()->create(['name' => 'Alpha billing']);
        $attributes = [
            'organization_id' => $workspace->id, 'created_by_user_id' => $admin->id,
            'plan_code' => 'socialite-199', 'mode' => 'live', 'currency' => 'INR',
            'amount' => 19900, 'access_days' => 30, 'paid_at' => '2026-12-03 17:00:00',
        ];
        $partial = RazorpayOrder::query()->create($attributes + ['order_id' => 'order_alpha', 'payment_id' => 'pay_alpha']);
        $full = RazorpayOrder::query()->create($attributes + [
            'order_id' => 'order_full', 'payment_id' => 'pay_full', 'refunded_at' => '2026-12-03 20:00:00',
        ]);
        RazorpayOrder::query()->create([
            'mode' => 'test', 'order_id' => 'order_test', 'payment_id' => 'pay_test',
        ] + $attributes);
        $partial->events()->make(['type' => 'partial_refund', 'reference' => 'rfnd_alpha', 'source' => 'webhook', 'amount' => 4900])
            ->forceFill(['created_at' => '2026-12-03 18:45:00'])->save();
        $email = \App\Orchestration\Mailer::send($admin->email, 'Receipt', '<p>Receipt test</p>');
        $email->update(['status' => 'sent', 'attempts' => 1, 'sent_at' => '2026-12-03 17:10:00']);
        $partial->events()->make([
            'type' => 'payment_captured', 'reference' => 'pay_alpha', 'source' => 'checkout', 'email_outbox_id' => $email->id,
        ])
            ->forceFill(['created_at' => '2026-12-03 17:00:00'])->save();
        $full->events()->make(['type' => 'partial_refund', 'reference' => 'rfnd_full', 'source' => 'webhook', 'amount' => 4900])
            ->forceFill(['created_at' => '2026-12-03 18:00:00'])->save();

        $base = '/api/console/billing/razorpay';
        $this->getJson($base.'/analytics')->assertUnauthorized();
        $this->withUnencryptedCookie('socialite_console', $this->login($admin));
        $filters = '?'.http_build_query([
            'mode' => 'live', 'from' => '2026-12-04', 'to' => '2026-12-04', 'dateBy' => 'activity',
            'workspace' => 'alpha', 'customer' => $admin->email, 'q' => 'rfnd_alpha',
            'event' => 'partial_refund', 'source' => 'webhook', 'email' => 'none',
        ]);

        $this->getJson($base.$filters)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.orderId', 'order_alpha');
        $this->getJson($base.'/activity'.$filters)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.reference', 'rfnd_alpha')->assertJsonPath('items.0.amount', 4900);
        $this->getJson($base.'/analytics'.$filters)->assertOk()->assertJsonPath('totals.0.net', 15000)
            ->assertJsonPath('trend.0.day', '2026-12-04')->assertJsonPath('trend.0.count', 1)
            ->assertJsonPath('eventCounts.0.count', 1);
        $this->getJson($base.'/analytics?mode=live')->assertOk()->assertJsonPath('totals.0.gross', 39800)
            ->assertJsonPath('totals.0.refundAmount', 24800)->assertJsonPath('totals.0.net', 15000);
        $this->getJson($base.'/activity?source=checkout&email=sent&event=payment_captured')->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.emailAttempts', 1)
            ->assertJsonPath('items.0.reference', 'pay_alpha');
        $this->getJson($base.'/activity?dateBy=activity&from=2026-12-05&to=2026-12-04')->assertUnprocessable();
        $pdf = $this->get($base.'/report'.$filters)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertDatabaseHas('admin_console_audit', ['actor_id' => $admin->id, 'action' => 'billing.razorpay_report_exported']);
    }

    public function test_email_challenge_is_single_use_and_bound_to_the_admin_identity(): void
    {
        config(['postiz.admin_email_verification' => true]);
        $admin = $this->account(true);
        $body = null;
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$body): void {
            $body = $event->message->getTextBody();
        });
        $response = $this->postJson('/api/console/session', ['email' => $admin->email, 'password' => self::PASSWORD], ['Origin' => self::ORIGIN])
            ->assertAccepted()->assertCookieMissing('socialite_console');
        $this->assertSame(1, preg_match('/\b[0-9]{6}\b/', (string) $body, $matches));
        $data = ['challenge' => $response->json('challenge'), 'code' => $matches[0]];
        $wrong = $data['code'] === '000000' ? '999999' : '000000';
        $this->postJson('/api/console/session/verify', [...$data, 'code' => $wrong], ['Origin' => self::ORIGIN])->assertUnauthorized();
        $this->postJson('/api/console/session/verify', $data, ['Origin' => self::ORIGIN])->assertOk()->assertCookie('socialite_console', encrypted: false);
        $this->postJson('/api/console/session/verify', $data, ['Origin' => self::ORIGIN])->assertUnauthorized();
    }

    public function test_monitoring_and_settings_are_live_and_queue_data_is_allowlisted(): void
    {
        $admin = $this->account(true);
        $this->withUnencryptedCookie('socialite_console', $this->login($admin));
        $workspace = Organization::query()->create(['name' => 'Console test workspace']);
        $channel = SocialConnection::query()->create([
            'organization_id' => $workspace->id, 'provider' => 'telegram', 'account_id' => 'console-test', 'handle' => 'console-test',
            'access_token' => 'private credential', 'access_expires_at' => now()->addDay(),
        ]);
        $post = Post::query()->create([
            'organization_id' => $workspace->id, 'social_connection_id' => $channel->id, 'content' => 'test',
            'group_key' => (string) Str::uuid(), 'publish_date' => now(), 'state' => 'ERROR', 'last_error' => 'Provider token is private',
        ]);
        $job = OrchestratorJob::query()->create([
            'type' => 'media.process', 'status' => 'queued', 'available_at' => now(), 'payload' => ['privateValue' => 'private'],
        ]);
        $this->getJson('/api/console/dashboard?days=7')->assertOk()->assertJsonCount(7, 'trend');
        $this->getJson('/api/console/channels?provider=telegram')->assertOk()->assertJsonFragment(['id' => $channel->id, 'status' => 'Expiring soon'])
            ->assertJsonMissingPath('items.0.access_token');
        $this->getJson('/api/console/errors?provider=telegram&q=console-test')->assertOk()
            ->assertJsonFragment(['id' => $post->id, 'message' => 'Publishing failed. Provider details were withheld.']);
        $this->getJson('/api/console/queues?queue=media')->assertOk()->assertJsonFragment(['id' => $job->id])->assertJsonMissingPath('items.0.payload');
        $this->getJson('/api/console/users?status=active')->assertOk()->assertJsonFragment(['email' => $admin->email]);

        $payload = ['appName' => 'Company Ops', 'supportEmail' => 'ops@example.test', 'refreshIntervalSec' => 12,
            'autoRetry' => false, 'tokenAlerts' => true, 'strictOrigin' => true, 'revision' => 0];
        $this->putJson('/api/console/settings', $payload, ['Origin' => self::ORIGIN])->assertOk()->assertJsonPath('revision', 1);
        $this->putJson('/api/console/settings', $payload, ['Origin' => self::ORIGIN])->assertConflict();
        $this->getJson('/api/console/settings')->assertOk()->assertJsonPath('settings.appName', 'Company Ops');
        $this->assertSame(0, Artisan::call('postiz:admin-token-digest'));
        $this->assertSame(0, Artisan::call('postiz:admin-token-digest'));
        $this->assertEquals(1, DB::table('admin_console_digests')->whereNotNull('sent_at')->count());
    }

    public function test_operator_invite_limits_access_and_can_be_revoked(): void
    {
        $admin = $this->account(true);
        $operator = $this->account();
        $body = null;
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$body): void {
            $body = $event->message->getTextBody();
        });
        $adminToken = $this->login($admin);
        $this->withUnencryptedCookie('socialite_console', $adminToken)
            ->postJson('/api/console/invitations', ['email' => $operator->email], ['Origin' => self::ORIGIN])->assertCreated();
        $this->assertSame(1, preg_match('/#invite=([a-f0-9]{64})/', (string) $body, $matches));
        $data = ['email' => $operator->email, 'password' => self::PASSWORD, 'token' => $matches[1]];
        $this->postJson('/api/console/invitations/accept', $data, ['Origin' => self::ORIGIN])->assertOk();
        $this->postJson('/api/console/invitations/accept', $data, ['Origin' => self::ORIGIN])->assertUnauthorized();
        $this->withUnencryptedCookie('socialite_console', '');
        $operatorToken = $this->login($operator);
        $this->withUnencryptedCookie('socialite_console', $operatorToken)->getJson('/api/console/dashboard')->assertOk();
        $this->getJson('/api/console/users')->assertForbidden();
        $this->getJson('/api/console/cron')->assertForbidden();
        $this->getJson('/api/console/cron/runs/'.Str::uuid().'/log')->assertForbidden();
        $this->getJson('/api/console/subscriptions')->assertForbidden();
        $this->withUnencryptedCookie('socialite_console', $adminToken)->deleteJson('/api/console/operators/'.$operator->id, [], ['Origin' => self::ORIGIN])->assertOk();
        $this->withUnencryptedCookie('socialite_console', $operatorToken)->getJson('/api/console/dashboard')->assertUnauthorized();
    }

    public function test_workspace_support_and_stripe_reads_stay_scoped_to_the_selected_account(): void
    {
        $admin = $this->account(true);
        $member = $this->account();
        $workspace = Organization::query()->create(['name' => 'Selected workspace']);
        $member->memberships()->create(['organization_id' => $workspace->id])->forceFill(['role' => 'USER'])->save();
        $subscription = Subscription::query()->create([
            'organization_id' => $workspace->id, 'subscription_tier' => 'PRO', 'period' => 'MONTHLY',
            'customer_id' => 'cus_selected', 'total_channels' => 40, 'payment_provider' => 'stripe',
        ]);
        config(['postiz.stripe_secret_key' => 'stripe-test-secret']);
        Http::fake(['https://api.stripe.com/v1/invoices*' => Http::response(['data' => [
            ['id' => 'inv_selected', 'customer' => 'cus_selected', 'total' => 1550, 'currency' => 'usd', 'created' => now()->timestamp],
            ['id' => 'inv_other', 'customer' => 'cus_other', 'total' => 25, 'currency' => 'usd', 'created' => now()->timestamp],
        ]])]);
        $this->withUnencryptedCookie('socialite_console', $this->login($admin));
        $this->postJson('/api/console/workspaces/'.$workspace->id.'/support-view', [
            'userId' => $member->id, 'reason' => 'Diagnose publishing status', 'password' => self::PASSWORD,
        ], ['Origin' => self::ORIGIN])->assertOk()->assertJsonPath('workspace', $workspace->name);
        $this->assertDatabaseHas('admin_console_audit', ['actor_id' => $admin->id, 'action' => 'workspace.read_as_user', 'target_id' => $workspace->id]);
        $this->getJson('/api/console/subscriptions/'.$subscription->id.'/invoices')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.amountLabel', 'USD 15.50');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'customer=cus_selected'));
    }

    private function account(bool $admin = false): User
    {
        return User::query()->forceCreate([
            'email' => Str::lower(Str::random(12)).'@example.test', 'name' => 'Console user', 'provider_name' => 'LOCAL', 'timezone' => 0,
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]), 'activated' => true, 'is_super_admin' => $admin,
        ]);
    }

    private function login(User $user): string
    {
        return $this->postJson('/api/console/session', ['email' => $user->email, 'password' => self::PASSWORD], ['Origin' => self::ORIGIN])
            ->assertOk()->getCookie('socialite_console', false)->getValue();
    }
}

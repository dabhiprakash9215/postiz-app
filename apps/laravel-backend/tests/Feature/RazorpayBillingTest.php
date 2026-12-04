<?php

namespace Tests\Feature;

use App\Models\RazorpayOrder;
use App\Models\EmailOutbox;
use App\Models\OrganizationMembership;
use App\Orchestration\Mailer;
use Database\Seeders\BillingPlanSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

class RazorpayBillingTest extends TestCase
{
    use DatabaseTransactions;

    private string $paymentStatus = 'authorized';
    private int $paymentAmount = 19900;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config([
            'postiz.razorpay_required' => true,
            'postiz.razorpay_key_id' => 'rzp_test_example',
            'postiz.razorpay_key_secret' => 'checkout-secret',
            'postiz.razorpay_webhook_secret' => 'webhook-secret',
            'postiz.frontend_url' => 'https://socialite.example.test',
        ]);
        (new BillingPlanSeeder)->run();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.razorpay.com/v1/orders/order_example/payments' => fn () => Http::response([
                'items' => [['id' => 'pay_example', 'status' => $this->paymentStatus]],
            ]),
            'https://api.razorpay.com/v1/orders' => fn () => Http::response([
                'id' => 'order_example', 'amount' => 19900, 'currency' => 'INR',
            ]),
            'https://api.razorpay.com/v1/payments/pay_example' => fn () => Http::response([
                'id' => 'pay_example', 'order_id' => 'order_example', 'amount' => $this->paymentAmount,
                'currency' => 'INR', 'status' => $this->paymentStatus,
                'captured' => $this->paymentStatus !== 'authorized',
            ]),
        ]);
    }

    public function test_only_a_captured_payment_for_the_workspace_opens_dashboard_and_api(): void
    {
        $auth = $this->account();
        $other = $this->account();
        $this->getJson('/api/user/self', $auth)->assertOk()->assertJsonPath('requiresPayment', true);
        $this->getJson('/api/posts', $auth)->assertStatus(402);
        $this->postJson('/api/billing/sync', ['billing' => 'PRO'], $auth)->assertNotFound();
        $this->getJson('/api/billing/razorpay', $auth)->assertOk()->assertJsonPath('plan.amount', 19900);

        $this->postJson('/api/billing/razorpay/order', ['amount' => 1, 'currency' => 'USD'], $auth)
            ->assertOk()->assertJsonPath('amount', 19900);
        $this->postJson('/api/billing/razorpay/order', [], $auth)->assertJsonPath('orderId', 'order_example');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['amount'] === 19900 && $request['currency'] === 'INR');

        $checkout = $this->checkout();
        $this->postJson('/api/billing/razorpay/verify', $checkout, $other)->assertNotFound();
        $this->postJson('/api/billing/razorpay/verify', ['razorpay_signature' => str_repeat('0', 64)] + $checkout, $auth)->assertStatus(400);
        $this->postJson('/api/billing/razorpay/verify', $checkout, $auth)->assertOk()->assertJsonPath('accessUntil', null);
        $this->getJson('/api/posts', $auth)->assertStatus(402);

        $this->paymentStatus = 'captured';
        $this->paymentAmount = 19800;
        $this->postJson('/api/billing/razorpay/verify', $checkout, $auth)->assertUnprocessable();
        $this->paymentAmount = 19900;
        $this->postJson('/api/billing/razorpay/verify', $checkout, $auth)
            ->assertOk()->assertJsonPath('accessUntil', now()->addDays(30)->toISOString());

        $user = $this->getJson('/api/user/self', $auth)->assertJsonPath('requiresPayment', false);
        $apiKey = ['Authorization' => $user->json('publicApi')];
        $this->getJson('/api/posts?startDate=2026-12-01&endDate=2026-12-31', $auth)->assertOk();
        $this->getJson('/api/public/v1/me', $apiKey)->assertOk();
        $this->getJson('/api/posts', $other)->assertStatus(402);
        $this->postJson('/api/billing/razorpay/order', [], $auth)->assertConflict();

        config(['postiz.razorpay_key_id' => 'rzp_live_example']);
        $this->getJson('/api/public/v1/me', $apiKey)->assertStatus(402);
        config(['postiz.razorpay_key_id' => 'rzp_test_example']);
        $this->travel(30)->days();
        $this->getJson('/api/posts', $auth)->assertStatus(402);
        $this->getJson('/api/public/v1/me', $apiKey)->assertStatus(402);
    }

    public function test_webhooks_handle_capture_replay_and_full_refund(): void
    {
        $auth = $this->account();
        $this->postJson('/api/billing/razorpay/order', [], $auth)->assertOk();
        $this->paymentStatus = 'captured';
        $this->webhook('payment.captured', false)->assertStatus(400);
        $this->getJson('/api/posts', $auth)->assertStatus(402);
        $this->webhook('payment.captured')->assertOk();
        $expires = RazorpayOrder::query()->firstOrFail()->access_until;
        $this->travel(1)->day();
        $this->webhook('payment.captured')->assertOk();
        $this->assertEquals($expires, RazorpayOrder::query()->firstOrFail()->access_until);

        $this->paymentStatus = 'refunded';
        $this->webhook('refund.processed')->assertOk();
        $this->paymentStatus = 'captured';
        $this->webhook('payment.captured')->assertOk();
        $this->getJson('/api/posts', $auth)->assertStatus(402);
    }

    public function test_admin_can_recover_a_captured_payment_without_the_checkout_callback(): void
    {
        $auth = $this->account();
        $this->postJson('/api/billing/razorpay/order', [], $auth)->assertOk();
        $this->paymentStatus = 'captured';
        $this->postJson('/api/billing/razorpay/refresh', [], $auth)
            ->assertOk()->assertJsonPath('paymentId', 'pay_example');
        $this->getJson('/api/posts?startDate=2026-12-01&endDate=2026-12-31', $auth)->assertOk();
    }

    public function test_payment_history_receipts_and_emails_are_scoped_and_deduplicated(): void
    {
        $auth = $this->account();
        $other = $this->account();
        $user = $this->getJson('/api/user/self', $auth)->assertOk()->json();
        $this->postJson('/api/billing/razorpay/order', [], $auth)->assertOk();
        $order = RazorpayOrder::query()->firstOrFail();
        $url = '/api/billing/razorpay/payments/'.$order->id;
        $this->getJson($url.'/receipt', $auth)->assertNotFound();
        $this->webhook('payment.failed', false)->assertStatus(400);
        $this->webhook('payment.failed')->assertOk();
        $this->webhook('payment.failed')->assertOk();
        $this->paymentStatus = 'captured';
        $this->webhook('payment.captured')->assertOk();
        $this->webhook('payment.captured')->assertOk();
        $this->getJson('/api/billing/razorpay/payments', $other)->assertJsonCount(0, 'items');
        $this->getJson($url.'/events', $other)->assertNotFound();
        $this->getJson($url.'/receipt', $other)->assertNotFound();
        $otherId = $this->getJson('/api/user/self', $other)->assertOk()->json('id');
        (new OrganizationMembership(['user_id' => $otherId, 'organization_id' => $user['orgId']]))
            ->forceFill(['role' => 'USER'])->save();
        $asMember = $other + ['showorg' => $user['orgId']];
        $this->getJson('/api/billing/razorpay/payments', $asMember)->assertJsonCount(0, 'items');
        $this->getJson($url.'/receipt', $asMember)->assertNotFound();

        $this->getJson('/api/billing/razorpay/payments', $auth)->assertJsonPath('items.0.hasReceipt', true);
        $this->getJson($url.'/events', $auth)->assertOk()->assertJsonCount(3, 'items')
            ->assertJsonFragment(['type' => 'payment_failed'])
            ->assertJsonFragment(['type' => 'payment_captured', 'emailStatus' => 'queued']);
        $email = EmailOutbox::query()->where('to', $user['email'])->sole();
        $this->assertStringContainsString('https://socialite.example.test/billing', $email->html);
        $this->assertStringContainsString('INR 199.00', $email->html);
        config(['mail.default' => 'array']);
        $sentTo = null;
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$sentTo): void {
            $sentTo = $event->message->getTo()[0]->getAddress();
        });
        Mailer::deliver($email);
        $this->assertSame($user['email'], $sentTo);

        $this->webhook('refund.processed', refund: [
            'id' => 'rfnd_partial', 'payment_id' => 'pay_example', 'currency' => 'INR',
            'status' => 'processed', 'amount' => 4900,
        ])->assertOk();
        $this->getJson($url.'/events', $auth)->assertJsonFragment(['type' => 'partial_refund', 'amount' => 4900]);
        $this->getJson('/api/user/self', $auth)->assertJsonPath('requiresPayment', false);

        $this->paymentStatus = 'refunded';
        $this->webhook('refund.processed')->assertOk();
        $this->webhook('refund.processed')->assertOk();
        $this->assertSame(2, EmailOutbox::query()->where('to', $user['email'])->count());
        OrganizationMembership::query()->where('user_id', $user['id'])->update(['role' => 'USER']);
        $this->getJson('/api/billing/razorpay/payments', $auth)->assertJsonPath('items.0.status', 'Refunded');
        $receipt = $this->get($url.'/receipt', $auth)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $receipt->getContent());
    }

    private function account(): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => Str::uuid().'@example.test',
            'company' => 'Billing Workspace',
            'provider' => 'LOCAL',
            'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function checkout(): array
    {
        return [
            'razorpay_order_id' => 'order_example',
            'razorpay_payment_id' => 'pay_example',
            'razorpay_signature' => hash_hmac('sha256', 'order_example|pay_example', 'checkout-secret'),
        ];
    }

    private function webhook(string $event, bool $valid = true, array $refund = []): TestResponse
    {
        $payload = json_encode([
            'event' => $event,
            'payload' => [
                'payment' => ['entity' => ['id' => 'pay_example', 'order_id' => 'order_example']],
                'refund' => ['entity' => $refund],
            ],
        ], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/payment/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $valid ? hash_hmac('sha256', $payload, 'webhook-secret') : 'invalid',
        ], $payload);
    }
}

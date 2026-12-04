<?php

namespace App\Services\Billing;

use App\Models\Organization;
use App\Models\RazorpayOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class RazorpayBilling
{
    public const PLAN = 'socialite-199';

    public function __construct(private RazorpayPaymentHistory $history) {}

    public function required(): bool
    {
        return (bool) config('postiz.razorpay_required');
    }

    public function allows(string $organizationId): bool
    {
        return ! $this->required() || $this->activeOrder($organizationId) !== null;
    }

    public function activeOrder(string $organizationId): ?RazorpayOrder
    {
        return $this->orders($organizationId)
            ->whereNotNull('paid_at')
            ->whereNull('refunded_at')
            ->where('access_until', '>', now())
            ->orderByDesc('access_until')
            ->first();
    }

    public function plan(): ?object
    {
        return DB::table('billing_plans')->where('code', self::PLAN)->first();
    }

    public function configured(): bool
    {
        return (string) config('postiz.razorpay_key_id') !== ''
            && (string) config('postiz.razorpay_key_secret') !== ''
            && (string) config('postiz.razorpay_webhook_secret') !== '';
    }

    public function createOrder(string $organizationId, string $userId): RazorpayOrder
    {
        $plan = $this->plan();
        abort_unless($this->configured() && $plan, 503, 'Razorpay billing is currently unavailable.');

        return DB::transaction(function () use ($organizationId, $userId, $plan): RazorpayOrder {
            Organization::query()->lockForUpdate()->findOrFail($organizationId);
            abort_if($this->activeOrder($organizationId), 409, 'This workspace already has active access.');

            $pending = $this->orders($organizationId)->where('status', 'pending')->latest()->first();
            if ($pending) {
                return $pending;
            }

            try {
                $response = $this->client()->post('orders', [
                    'amount' => (int) $plan->amount,
                    'currency' => $plan->currency,
                    'receipt' => (string) Str::uuid(),
                    'partial_payment' => false,
                ]);
            } catch (ConnectionException) {
                abort(502, 'Could not reach Razorpay. Please try again.');
            }
            $orderId = $response->json('id');
            abort_unless($response->successful() && is_string($orderId)
                && preg_match('/\Aorder_[a-zA-Z0-9]{1,56}\z/', $orderId)
                && $response->json('amount') === (int) $plan->amount
                && $response->json('currency') === $plan->currency, 502, 'Razorpay could not create the order.');

            $order = RazorpayOrder::query()->create([
                'organization_id' => $organizationId,
                'created_by_user_id' => $userId,
                'plan_code' => $plan->code,
                'mode' => $this->mode(),
                'order_id' => $orderId,
                'amount' => $plan->amount,
                'currency' => $plan->currency,
                'access_days' => $plan->access_days,
            ]);
            $this->history->record($order, 'order_created', $orderId, 'checkout');

            return $order;
        });
    }

    public function verifyCheckout(string $organizationId, array $checkout): void
    {
        abort_unless($this->configured(), 503, 'Razorpay billing is currently unavailable.');
        $order = $this->orders($organizationId)->where('order_id', $checkout['razorpay_order_id'])->firstOrFail();
        $paymentId = $checkout['razorpay_payment_id'];
        $expected = hash_hmac('sha256', $order->order_id.'|'.$paymentId, (string) config('postiz.razorpay_key_secret'));
        abort_unless(hash_equals($expected, $checkout['razorpay_signature']), 400, 'Invalid Razorpay payment signature.');

        $this->reconcile($order, $paymentId, 'checkout');
    }

    public function reconcileWebhook(string $orderId, string $paymentId, string $event, array $payment, array $refund): void
    {
        $order = RazorpayOrder::query()->where('mode', $this->mode())->where('order_id', $orderId)->first();
        if (! $order) {
            return;
        }
        if (in_array($event, ['payment.authorized', 'payment.failed'], true)) {
            $reason = $payment['error_reason'] ?? $payment['error_code'] ?? null;
            $this->history->record($order, str_replace('.', '_', $event), $paymentId, 'webhook',
                is_string($reason) ? $reason : null);

            return;
        }
        $this->reconcile($order, $paymentId, 'webhook');
        $refundId = $refund['id'] ?? null;
        $amount = $refund['amount'] ?? null;
        if ($event === 'refund.processed' && is_string($refundId) && preg_match('/\Arfnd_[a-zA-Z0-9]{1,59}\z/', $refundId)
            && ($refund['payment_id'] ?? null) === $paymentId && ($refund['currency'] ?? null) === $order->currency
            && ($refund['status'] ?? null) === 'processed' && is_int($amount) && $amount > 0 && $amount < $order->amount) {
            $this->history->record($order, 'partial_refund', $refundId, 'webhook', amount: $amount);
        }
    }

    public function refreshPending(string $organizationId): void
    {
        $order = $this->orders($organizationId)->where('status', 'pending')->latest()->first();
        if (! $order || ! $this->configured()) {
            return;
        }

        try {
            $response = $this->client()->get('orders/'.$order->order_id.'/payments');
        } catch (ConnectionException) {
            abort(502, 'Could not check the payment with Razorpay.');
        }
        $items = $response->json('items');
        abort_unless($response->successful() && is_array($items), 502, 'Could not check the payment with Razorpay.');
        foreach ($items as $payment) {
            $id = $payment['id'] ?? null;
            if (is_string($id) && preg_match('/\Apay_[a-zA-Z0-9]{1,60}\z/', $id)
                && (($payment['status'] ?? null) === 'captured' || ($payment['captured'] ?? false) === true)) {
                $this->reconcile($order, $id, 'refresh');

                return;
            }
        }
    }

    public function reconcilePendingOrders(): array
    {
        if (! $this->configured()) {
            return ['checked' => 0, 'captured' => 0, 'failed' => 0, 'errors' => 0];
        }

        $counts = ['checked' => 0, 'captured' => 0, 'failed' => 0, 'errors' => 0];
        RazorpayOrder::query()->where('mode', $this->mode())->where('status', 'pending')->orderBy('id')->lazyById(100)
            ->each(function (RazorpayOrder $order) use (&$counts): void {
                $counts['checked']++;
                try {
                    $response = $this->client()->get('orders/'.$order->order_id.'/payments', ['count' => 100]);
                    $items = $response->json('items');
                    if (! $response->successful() || ! is_array($items)) {
                        $counts['errors']++;
                        return;
                    }

                    foreach ($items as $payment) {
                        $paymentId = $payment['id'] ?? null;
                        if (! is_string($paymentId) || ! preg_match('/\\Apay_[a-zA-Z0-9]{1,60}\\z/', $paymentId)) {
                            continue;
                        }
                        $this->reconcile($order, $paymentId, 'cron');
                        if ($order->fresh()?->status === 'captured') {
                            $counts['captured']++;
                            return;
                        }
                    }

                    if ($order->created_at->lte(now()->subMinutes(15))) {
                        $updated = RazorpayOrder::query()->whereKey($order->id)->where('status', 'pending')
                            ->whereNull('paid_at')->whereNull('refunded_at')->update(['status' => 'failed', 'updated_at' => now()]);
                        if ($updated) {
                            $counts['failed']++;
                            $this->history->record($order->fresh(), 'payment_failed', $order->order_id, 'cron', 'checkout_timeout');
                        }
                    }
                } catch (Throwable) {
                    $counts['errors']++;
                }
            });

        return $counts;
    }

    private function reconcile(RazorpayOrder $order, string $paymentId, string $source): void
    {
        try {
            $response = $this->client()->get('payments/'.$paymentId);
        } catch (ConnectionException) {
            abort(502, 'Could not verify the payment with Razorpay.');
        }
        abort_unless($response->successful(), 502, 'Could not verify the payment with Razorpay.');
        $payment = $response->json();
        abort_unless(is_array($payment)
            && ($payment['id'] ?? null) === $paymentId
            && ($payment['order_id'] ?? null) === $order->order_id
            && ($payment['amount'] ?? null) === $order->amount
            && ($payment['currency'] ?? null) === $order->currency, 422, 'Payment details do not match the order.');

        $refunded = ($payment['status'] ?? null) === 'refunded'
            || ($payment['amount_refunded'] ?? 0) >= $order->amount;
        if ($refunded ? ($payment['captured'] ?? false) !== true : ($payment['status'] ?? null) !== 'captured') {
            if (in_array($payment['status'] ?? null, ['authorized', 'failed'], true)) {
                $this->history->record($order, 'payment_'.$payment['status'], $paymentId, $source);
            }

            return;
        }

        DB::transaction(function () use ($order, $paymentId, $refunded, $source): void {
            Organization::withTrashed()->lockForUpdate()->findOrFail($order->organization_id);
            $current = RazorpayOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($current->refunded_at || ($current->payment_id && $current->payment_id !== $paymentId)) {
                return;
            }
            if ($refunded) {
                $current->update(['payment_id' => $paymentId, 'status' => 'refunded', 'refunded_at' => now()]);
                $this->history->record($current, 'payment_refunded', $paymentId, $source);
            } elseif (! $current->paid_at) {
                $now = now();
                $current->update([
                    'payment_id' => $paymentId,
                    'status' => 'captured',
                    'paid_at' => $now,
                    'access_until' => $now->copy()->addDays($current->access_days),
                ]);
                $this->history->record($current, 'payment_captured', $paymentId, $source);
            }
        });
    }

    private function orders(string $organizationId): Builder
    {
        return RazorpayOrder::query()->where('organization_id', $organizationId)->where('mode', $this->mode());
    }

    private function mode(): string
    {
        return str_starts_with((string) config('postiz.razorpay_key_id'), 'rzp_test_') ? 'test' : 'live';
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl('https://api.razorpay.com/v1')
            ->withBasicAuth((string) config('postiz.razorpay_key_id'), (string) config('postiz.razorpay_key_secret'))
            ->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(12);
    }
}

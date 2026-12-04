<?php

namespace App\Http\Controllers;

use App\Models\RazorpayOrder;
use App\Policies\MembershipPolicy;
use App\Services\Billing\RazorpayBilling;
use App\Services\Billing\RazorpayPaymentHistory;
use App\Services\Billing\RazorpayReceipt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class RazorpayController
{
    public function __construct(private RazorpayBilling $billing) {}

    public function status(Request $request): JsonResponse
    {
        abort_unless($this->billing->required(), 404);
        $plan = $this->billing->plan();
        $order = $this->billing->activeOrder($request->attributes->get('organization')->id);
        $canPay = MembershipPolicy::mayManageTeam($request->attributes->get('membership'));

        return response()->json([
            'canPay' => $canPay,
            'checkoutAvailable' => $this->billing->configured() && $plan !== null,
            'accessUntil' => $order?->access_until?->toISOString(),
            'paymentId' => $canPay || $order?->created_by_user_id === $request->user()->id ? $order?->payment_id : null,
            'plan' => $plan ? [
                'name' => $plan->name,
                'amount' => (int) $plan->amount,
                'currency' => $plan->currency,
                'accessDays' => (int) $plan->access_days,
            ] : null,
        ])->header('Cache-Control', 'no-store');
    }

    public function order(Request $request): JsonResponse
    {
        $order = $this->billing->createOrder($this->billableOrganization($request), $request->user()->id);

        return response()->json([
            'key' => config('postiz.razorpay_key_id'),
            'orderId' => $order->order_id,
            'amount' => $order->amount,
            'currency' => $order->currency,
        ])->header('Cache-Control', 'no-store');
    }

    public function verify(Request $request): JsonResponse
    {
        $organizationId = $this->billableOrganization($request);
        $checkout = $request->validate([
            'razorpay_order_id' => ['required', 'string', 'regex:/\Aorder_[a-zA-Z0-9]{1,56}\z/'],
            'razorpay_payment_id' => ['required', 'string', 'regex:/\Apay_[a-zA-Z0-9]{1,60}\z/'],
            'razorpay_signature' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $this->billing->verifyCheckout($organizationId, $checkout);

        return $this->status($request);
    }

    public function refresh(Request $request): JsonResponse
    {
        $this->billing->refreshPending($this->billableOrganization($request));

        return $this->status($request);
    }

    public function payments(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);
        $page = $this->visibleOrders($request)->latest()->orderByDesc('id')->paginate(20)
            ->through(fn (RazorpayOrder $order) => [
                'id' => $order->id,
                'orderId' => $order->order_id,
                'paymentId' => $order->payment_id,
                'amount' => $order->amount,
                'currency' => $order->currency,
                'mode' => $order->mode,
                'status' => match ($order->status) {
                    'refunded' => 'Refunded', 'captured' => 'Captured', 'failed' => 'Failed', default => 'Pending',
                },
                'createdAt' => $order->created_at->toISOString(),
                'hasReceipt' => (bool) ($order->payment_id && ($order->paid_at || $order->refunded_at)),
            ]);

        return response()->json(['items' => $page->items(), 'page' => $page->currentPage(), 'pages' => $page->lastPage()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function paymentEvents(Request $request, string $id, RazorpayPaymentHistory $history): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);
        $order = $this->visibleOrders($request)->findOrFail($id);

        return response()->json($history->timeline($order))->header('Cache-Control', 'private, no-store');
    }

    public function receipt(Request $request, string $id, RazorpayReceipt $receipt): Response
    {
        $order = $this->visibleOrders($request)->findOrFail($id);

        return $receipt->download($order, $request->attributes->get('organization')->name);
    }

    public function webhook(Request $request): JsonResponse
    {
        abort_unless($this->billing->required() && $this->billing->configured(), 503);
        $raw = $request->getContent();
        $expected = hash_hmac('sha256', $raw, (string) config('postiz.razorpay_webhook_secret'));
        abort_unless(hash_equals($expected, (string) $request->header('X-Razorpay-Signature')), 400, 'Invalid Razorpay webhook signature.');

        $event = json_decode($raw, true);
        abort_unless(is_array($event), 400, 'Invalid Razorpay webhook body.');
        if (in_array($event['event'] ?? null, ['payment.authorized', 'payment.failed', 'payment.captured', 'refund.processed'], true)) {
            $payment = $event['payload']['payment']['entity'] ?? [];
            $orderId = $payment['order_id'] ?? null;
            $paymentId = $payment['id'] ?? null;
            if (is_string($orderId) && preg_match('/\Aorder_[a-zA-Z0-9]{1,56}\z/', $orderId)
                && is_string($paymentId) && preg_match('/\Apay_[a-zA-Z0-9]{1,60}\z/', $paymentId)) {
                $this->billing->reconcileWebhook($orderId, $paymentId, $event['event'], (array) $payment,
                    (array) ($event['payload']['refund']['entity'] ?? []));
            }
        }

        return response()->json(['received' => true]);
    }

    private function visibleOrders(Request $request): Builder
    {
        $query = RazorpayOrder::query()->where('organization_id', $request->attributes->get('organization')->id);
        if (! MembershipPolicy::mayManageTeam($request->attributes->get('membership'))) {
            $query->where('created_by_user_id', $request->user()->id);
        }

        return $query;
    }

    private function billableOrganization(Request $request): string
    {
        abort_unless($this->billing->required(), 404);
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);

        return $request->attributes->get('organization')->id;
    }
}

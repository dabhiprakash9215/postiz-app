<?php

namespace App\Services\Billing;

use App\Models\OrganizationMembership;
use App\Models\Organization;
use App\Models\RazorpayOrder;
use App\Models\RazorpayPaymentEvent;
use App\Orchestration\Mailer;
use App\Policies\MembershipPolicy;

class RazorpayPaymentHistory
{
    public function record(RazorpayOrder $order, string $type, string $reference, string $source, ?string $reason = null, ?int $amount = null): void
    {
        $event = $order->events()->firstOrCreate(
            ['type' => $type, 'reference' => $reference],
            [
                'source' => $source,
                'reason' => $reason !== null && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $reason) ? $reason : null,
                'amount' => $amount,
            ],
        );
        if (! $event->wasRecentlyCreated || ! in_array($type, ['payment_captured', 'payment_refunded'], true)) {
            return;
        }

        $admins = OrganizationMembership::query()->where('organization_id', $order->organization_id)
            ->where('disabled', false)->whereIn('role', MembershipPolicy::ADMIN_ROLES)
            ->whereHas('user')->with('user:id,email')->orderBy('created_at')->orderBy('id')->get();
        $recipient = ($admins->firstWhere('user_id', $order->created_by_user_id) ?? $admins->first())?->user?->email;
        if (! $recipient) {
            return;
        }

        $captured = $type === 'payment_captured';
        $subject = ($order->mode === 'test' ? '[Test] ' : '').($captured ? 'Socialite payment confirmed' : 'Socialite payment refunded');
        $amount = e($order->currency.' '.number_format($order->amount / 100, 2));
        $payment = e($reference);
        $workspace = e(Organization::withTrashed()->whereKey($order->organization_id)->value('name') ?? 'Socialite workspace');
        $message = $captured
            ? "{$amount} was received. Workspace access is active until ".e($order->access_until->copy()->setTimezone('Asia/Kolkata')->format('j M Y, g:i A')).' IST.'
            : "Razorpay processed a full refund of {$amount}. Access associated with this payment has ended.";
        $frontend = rtrim((string) config('postiz.frontend_url'), '/');
        $link = $frontend === '' ? '' : '<p><a href="'.e($frontend.'/billing').'">Open billing and download your PDF receipt</a></p>';
        $email = Mailer::send($recipient, $subject, "<p><strong>{$workspace}</strong></p><p>{$message}</p><p>Payment reference {$payment}</p>{$link}");
        $event->update(['email_outbox_id' => $email?->id]);
    }

    public function timeline(RazorpayOrder $order, bool $forConsole = false): array
    {
        $page = $order->events()->with('email:id,status,sent_at,attempts')->latest('created_at')->orderByDesc('id')
            ->paginate(25)->through(fn (RazorpayPaymentEvent $event) => [
                'id' => $event->id,
                'type' => $event->type,
                'reference' => $event->reference,
                'at' => $event->created_at?->toISOString(),
                'reason' => $event->reason,
                'amount' => $event->amount,
                'currency' => $order->currency,
                'emailStatus' => $event->email?->status,
                'emailSentAt' => $event->email?->sent_at?->toISOString(),
            ] + ($forConsole ? ['source' => $event->source, 'emailAttempts' => $event->email?->attempts] : []));

        return ['items' => $page->items(), 'page' => $page->currentPage(), 'pages' => $page->lastPage()];
    }
}

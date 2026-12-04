<?php

namespace App\Services\Billing;

use App\Models\RazorpayOrder;
use Illuminate\Http\Response;

class RazorpayReceipt
{
    public function __construct(private BillingPdf $pdf) {}

    public function download(RazorpayOrder $order, string $workspace): Response
    {
        abort_unless($order->payment_id && ($order->paid_at || $order->refunded_at), 404);
        $html = view('billing.razorpay-receipt', [
            'order' => $order,
            'workspace' => $workspace,
            'amount' => $order->currency.' '.number_format($order->amount / 100, 2),
        ])->render();

        return $this->pdf->download($html, 'socialite-receipt-'.$order->id.'.pdf');
    }
}

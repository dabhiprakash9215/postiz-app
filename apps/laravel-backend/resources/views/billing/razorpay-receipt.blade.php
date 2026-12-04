<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Socialite payment receipt</title>
    <style>
        @page { margin: 48pt; }
        body { color: #182238; font: 11pt "DejaVu Sans", sans-serif; }
        h1 { margin: 6pt 0 20pt; font-size: 25pt; }
        .brand { color: #ad431e; font-size: 13pt; font-weight: bold; }
        .summary { background: #f3f5fa; padding: 18pt; margin: 18pt 0; }
        .amount { font-size: 24pt; font-weight: bold; }
        .status { color: #44526a; margin-top: 7pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { text-align: left; border-bottom: 1pt solid #e5eaf2; padding: 10pt 5pt; word-wrap: break-word; }
        th { width: 34%; color: #44526a; font-size: 10pt; }
        footer { margin-top: 28pt; color: #44526a; font-size: 9pt; }
    </style>
</head>
<body>
    <div class="brand">Socialite</div>
    <h1>Payment receipt</h1>
    <div class="summary">
        <div class="amount">{{ $amount }}</div>
        <div class="status">{{ $order->refunded_at ? 'Fully refunded' : 'Payment captured' }}{{ $order->mode === 'test' ? ' / Test mode' : '' }}</div>
    </div>
    <table>
        <tr><th>Workspace</th><td>{{ $workspace }}</td></tr>
        <tr><th>Plan</th><td>Socialite, {{ $order->access_days }} days</td></tr>
        <tr><th>Payment reference</th><td>{{ $order->payment_id }}</td></tr>
        <tr><th>Order reference</th><td>{{ $order->order_id }}</td></tr>
        @if ($order->paid_at)
            <tr><th>Payment confirmed</th><td>{{ $order->paid_at->copy()->setTimezone('Asia/Kolkata')->format('j M Y, g:i A') }} IST</td></tr>
        @endif
        @if ($order->refunded_at)
            <tr><th>Refund confirmed</th><td>{{ $order->refunded_at->copy()->setTimezone('Asia/Kolkata')->format('j M Y, g:i A') }} IST</td></tr>
        @elseif ($order->access_until)
            <tr><th>Access until</th><td>{{ $order->access_until->copy()->setTimezone('Asia/Kolkata')->format('j M Y, g:i A') }} IST</td></tr>
        @endif
    </table>
    <footer>Payment processed by Razorpay.</footer>
</body>
</html>

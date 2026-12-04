<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Socialite Razorpay report</title>
    <style>
        @page { margin: 38pt; }
        body { color: #172137; font: 9pt "DejaVu Sans", sans-serif; }
        h1 { margin: 5pt 0 7pt; font-size: 23pt; }
        h2 { margin: 18pt 0 7pt; font-size: 13pt; page-break-after: avoid; }
        .brand { color: #ad431e; font-weight: bold; font-size: 11pt; }
        .muted { color: #46536b; }
        .filters { background: #f3f5fa; padding: 11pt; line-height: 1.65; margin-top: 14pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; margin: 7pt 0; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { padding: 6pt 4pt; text-align: left; vertical-align: top; border-bottom: 1pt solid #e5eaf2; word-wrap: break-word; }
        th { background: #edf1f7; font-size: 8pt; }
        small { font-size: 7pt; }
    </style>
</head>
<body>
    @php
        $money = static fn ($amount, $currency) => $currency.' '.number_format($amount / 100, 2);
        $date = static fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->setTimezone('Asia/Kolkata')->format('d M Y, H:i') : '-';
        $selected = array_replace(['dateBy' => 'created', 'mode' => 'all', 'sort' => 'newest'], $filters);
        $labels = ['dateBy' => 'Date basis', 'from' => 'From', 'to' => 'To', 'mode' => 'Mode',
            'status' => 'Payment status', 'q' => 'Reference', 'workspace' => 'Workspace', 'customer' => 'Customer', 'event' => 'Event',
            'source' => 'Source', 'email' => 'Email status', 'sort' => 'Sort'];
        $activityLabels = ['none' => 'No email', 'amount_desc' => 'Highest amount', 'amount_asc' => 'Lowest amount'];
        $dateLabels = ['created' => 'Order created', 'captured' => 'Payment captured', 'refunded' => 'Full refund recorded', 'activity' => 'Activity recorded'];
    @endphp
    <div class="brand">Socialite</div>
    <h1>Razorpay report</h1>
    <div class="muted">Generated {{ $generatedAt }}. Date filters and report timestamps use IST.</div>
    <div class="filters">
        <strong>Applied filters</strong><br>
        @foreach ($selected as $key => $value)
            @php
                $display = match ($key) {
                    'dateBy' => $dateLabels[$value],
                    'q', 'workspace', 'customer', 'from', 'to' => $value,
                    default => $activityLabels[$value] ?? ucfirst(str_replace('_', ' ', $value)),
                };
            @endphp
            {{ $labels[$key] }}: {{ $display }}@if (!$loop->last) &nbsp; / &nbsp; @endif
        @endforeach
    </div>

    <h2>Payment totals</h2>
    <p class="muted">Totals cover every matching order. Gross is captured value. Net is gross less recorded refunds before fees.</p>
    @if ($analytics['totals'])
        <table>
            <thead><tr><th>Mode</th><th>Orders</th><th>Captured</th><th>Pending</th><th>Fully refunded</th><th>Gross</th><th>Refunds</th><th>Net</th></tr></thead>
            <tbody>
            @foreach ($analytics['totals'] as $row)
                <tr>
                    <td>{{ ucfirst($row['mode']) }}</td><td>{{ $row['orders'] }}</td><td>{{ $row['captured'] }}</td>
                    <td>{{ $row['pending'] }}</td><td>{{ $row['refunded'] }}</td><td>{{ $money($row['gross'], $row['currency']) }}</td>
                    <td>{{ $money($row['refundAmount'], $row['currency']) }}</td><td>{{ $money($row['net'], $row['currency']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @else
        <p>No orders matched.</p>
    @endif
    @if ($analytics['eventCounts'])
        <h2>Activity counts</h2>
        <p>
            @foreach ($analytics['eventCounts'] as $row)
                {{ ucfirst(str_replace('_', ' ', $row['type'])) }}: {{ $row['count'] }}@if (!$loop->last) &nbsp; / &nbsp; @endif
            @endforeach
        </p>
    @endif
    @if ($analytics['trend'])
        <h2>{{ $analytics['trendMetric'] }} by day</h2>
        <table>
            <thead><tr><th>Day (IST)</th><th>Count</th></tr></thead>
            <tbody>
                @foreach ($analytics['trend'] as $row)
                    <tr><td>{{ $row['day'] }}</td><td>{{ $row['count'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Orders</h2>
    @if ($paymentsTruncated)
        <p class="muted">Showing the first {{ $limit }} matching orders in the chosen sort order. Narrow the filters for a detailed export.</p>
    @endif
    @if ($payments->isEmpty())
        <p>No orders matched.</p>
    @else
        <table>
            <thead><tr><th style="width: 25%">Order and payment</th><th>Workspace</th><th>Status</th><th>Amount</th><th style="width: 23%">Dates (IST)</th></tr></thead>
            <tbody>
            @foreach ($payments as $row)
                <tr>
                    <td>{{ $row['orderId'] }}@if ($row['paymentId']) <br><small>{{ $row['paymentId'] }}</small>@endif</td>
                    <td>{{ $row['workspace'] }}<br><small>{{ $row['plan'] }}</small></td>
                    <td>{{ $row['status'] }}<br><small>{{ ucfirst($row['mode']) }}</small></td>
                    <td>{{ $money($row['amount'], $row['currency']) }}</td>
                    <td>
                        Created {{ $date($row['createdAt']) }}
                        @if ($row['paidAt'])<br><small>Captured {{ $date($row['paidAt']) }}</small>@endif
                        @if ($row['refundedAt'])<br><small>Refunded {{ $date($row['refundedAt']) }}</small>@endif
                        @if ($row['accessUntil'])<br><small>Access until {{ $date($row['accessUntil']) }}</small>@endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <h2>Activity logs</h2>
    @if ($activityTruncated)
        <p class="muted">Showing the first {{ $limit }} matching events in the chosen sort order. Narrow the filters for a detailed export.</p>
    @endif
    @if ($activity->isEmpty())
        <p>No activity matched.</p>
    @else
        <table>
            <thead><tr><th style="width: 23%">Event and reference</th><th>Workspace and order</th><th>Time and source</th><th>Details</th><th>Email</th></tr></thead>
            <tbody>
            @foreach ($activity as $row)
                <tr>
                    <td>{{ ucfirst(str_replace('_', ' ', $row['type'])) }}<br><small>{{ $row['reference'] }}</small></td>
                    <td>{{ $row['workspace'] }}<br><small>{{ $row['orderId'] }}</small></td>
                    <td>{{ $date($row['at']) }}<br><small>{{ ucfirst($row['source']) }} / {{ ucfirst($row['mode']) }}</small></td>
                    <td>{{ $row['amount'] === null ? '' : $money($row['amount'], $row['currency']) }}
                        @if ($row['reason'])<br><small>{{ str_replace('_', ' ', $row['reason']) }}</small>@endif</td>
                    <td>{{ $row['emailStatus'] ? ucfirst($row['emailStatus']) : '-' }}
                        @if ($row['emailAttempts'])<br><small>Attempts {{ $row['emailAttempts'] }}</small>@endif
                        @if ($row['emailSentAt'])<br><small>{{ $date($row['emailSentAt']) }}</small>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>

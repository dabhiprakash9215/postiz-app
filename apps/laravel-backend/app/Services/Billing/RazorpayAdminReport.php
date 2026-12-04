<?php

namespace App\Services\Billing;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RazorpayAdminReport
{
    public const EXPORT_LIMIT = 150;

    private const EVENT_TYPES = ['order_created', 'payment_authorized', 'payment_failed', 'payment_captured', 'payment_refunded', 'partial_refund'];

    private const DATE_COLUMNS = ['created' => 'o.created_at', 'captured' => 'o.paid_at', 'refunded' => 'o.refunded_at'];

    public function filters(Request $request): array
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'dateBy' => ['nullable', 'in:created,captured,refunded,activity'],
            'mode' => ['nullable', 'in:live,test'],
            'status' => ['nullable', 'in:pending,captured,failed,refunded'],
            'q' => ['nullable', 'string', 'max:120'],
            'workspace' => ['nullable', 'string', 'max:160'],
            'customer' => ['nullable', 'string', 'max:160'],
            'event' => ['nullable', 'in:'.implode(',', self::EVENT_TYPES)],
            'source' => ['nullable', 'in:checkout,webhook,refresh,cron,import'],
            'email' => ['nullable', 'in:queued,sending,sent,failed,none'],
            'sort' => ['nullable', 'in:newest,oldest,amount_desc,amount_asc'],
        ]);
        if (! empty($filters['from']) && ! empty($filters['to'])) {
            $request->validate(['to' => ['after_or_equal:from']]);
        }

        return array_filter($filters, fn ($value) => $value !== null && $value !== '');
    }

    public function payments(array $filters): LengthAwarePaginator
    {
        return $this->paymentRows($filters)->paginate(25)->through($this->presentPayment(...));
    }

    public function activities(array $filters): LengthAwarePaginator
    {
        return $this->activityRows($filters)->paginate(25)->through($this->presentActivity(...));
    }

    public function analytics(array $filters): array
    {
        $orders = $this->orders($filters);
        $partials = DB::table('razorpay_payment_events')->where('type', 'partial_refund')
            ->select('razorpay_order_id')->selectRaw('SUM(amount) AS total')->groupBy('razorpay_order_id');
        $totals = (clone $orders)->leftJoinSub($partials, 'refunds', 'refunds.razorpay_order_id', '=', 'o.id')
            ->select('o.mode', 'o.currency')->selectRaw('COUNT(*) AS orders')
            ->selectRaw('SUM(CASE WHEN o.paid_at IS NOT NULL OR o.refunded_at IS NOT NULL THEN 1 ELSE 0 END) AS captured')
            ->selectRaw("SUM(CASE WHEN o.status = 'pending' THEN 1 ELSE 0 END) AS pending")
            ->selectRaw('SUM(CASE WHEN o.refunded_at IS NOT NULL THEN 1 ELSE 0 END) AS refunded')
            ->selectRaw('SUM(CASE WHEN o.paid_at IS NOT NULL OR o.refunded_at IS NOT NULL THEN o.amount ELSE 0 END) AS gross')
            ->selectRaw('SUM(CASE WHEN o.refunded_at IS NOT NULL THEN o.amount WHEN o.paid_at IS NOT NULL THEN
                CASE WHEN COALESCE(refunds.total, 0) > o.amount THEN o.amount ELSE COALESCE(refunds.total, 0) END ELSE 0 END) AS refund_amount')
            ->groupBy('o.mode', 'o.currency')->orderBy('o.mode')->orderBy('o.currency')->get()
            ->map(fn ($row) => [
                'mode' => $row->mode, 'currency' => $row->currency,
                'orders' => (int) $row->orders, 'captured' => (int) $row->captured,
                'pending' => (int) $row->pending, 'refunded' => (int) $row->refunded,
                'gross' => (int) $row->gross, 'refundAmount' => (int) $row->refund_amount,
                'net' => (int) $row->gross - (int) $row->refund_amount,
            ])->all();

        $isActivity = ($filters['dateBy'] ?? null) === 'activity';
        $dateColumn = $isActivity ? 'e.created_at' : self::DATE_COLUMNS[$filters['dateBy'] ?? 'created'];
        $date = DB::connection()->getDriverName() === 'sqlite'
            ? "DATE({$dateColumn}, '+330 minutes')"
            : "DATE(DATE_ADD({$dateColumn}, INTERVAL 330 MINUTE))";
        $trendQuery = $isActivity ? $this->matchingActivities($filters) : clone $orders;
        $trend = $trendQuery->whereNotNull($dateColumn)->selectRaw("$date AS day, COUNT(*) AS total")
            ->groupByRaw($date)->orderByDesc('day')->limit(31)->get()->reverse()->values()
            ->map(fn ($row) => ['day' => $row->day, 'count' => (int) $row->total])->all();

        $eventCounts = $this->matchingActivities($filters)->select('e.type')->selectRaw('COUNT(*) AS total')
            ->groupBy('e.type')->orderBy('e.type')->get()
            ->map(fn ($row) => ['type' => $row->type, 'count' => (int) $row->total])->all();

        return ['totals' => $totals, 'trend' => $trend, 'trendMetric' => $isActivity ? 'Activity events' : 'Orders', 'eventCounts' => $eventCounts];
    }

    public function export(array $filters): array
    {
        $payments = $this->paymentRows($filters)->limit(self::EXPORT_LIMIT + 1)->get();
        $activity = $this->activityRows($filters)->limit(self::EXPORT_LIMIT + 1)->get();

        return [
            'filters' => $filters,
            'analytics' => $this->analytics($filters),
            'payments' => $payments->take(self::EXPORT_LIMIT)->map($this->presentPayment(...)),
            'activity' => $activity->take(self::EXPORT_LIMIT)->map($this->presentActivity(...)),
            'paymentsTruncated' => $payments->count() > self::EXPORT_LIMIT,
            'activityTruncated' => $activity->count() > self::EXPORT_LIMIT,
            'limit' => self::EXPORT_LIMIT,
            'generatedAt' => now()->setTimezone('Asia/Kolkata')->format('d M Y, H:i').' IST',
        ];
    }

    private function orders(array $filters): Builder
    {
        $query = DB::table('razorpay_orders as o')
            ->join('organizations as w', 'w.id', '=', 'o.organization_id')
            ->join('billing_plans as p', 'p.code', '=', 'o.plan_code')
            ->leftJoin('users as u', 'u.id', '=', 'o.created_by_user_id');

        if (($filters['dateBy'] ?? null) !== 'activity') {
            $date = self::DATE_COLUMNS[$filters['dateBy'] ?? 'created'];
            $query->whereNotNull($date);
            $this->dateRange($query, $date, $filters);
        }
        if (isset($filters['mode'])) {
            $query->where('o.mode', $filters['mode']);
        }
        if (isset($filters['workspace'])) {
            $this->contains($query, 'w.name', $filters['workspace']);
        }
        if (isset($filters['customer'])) {
            $query->where(function (Builder $customer) use ($filters): void {
                $this->contains($customer, 'u.email', $filters['customer']);
                $this->contains($customer, 'u.name', $filters['customer'], 'or');
            });
        }
        match ($filters['status'] ?? null) {
            'pending' => $query->where('o.status', 'pending'),
            'failed' => $query->where('o.status', 'failed'),
            'captured' => $query->whereNotNull('o.paid_at')->whereNull('o.refunded_at'),
            'refunded' => $query->whereNotNull('o.refunded_at'),
            default => null,
        };
        if (isset($filters['q'])) {
            $query->where(function (Builder $search) use ($filters): void {
                $this->contains($search, 'o.order_id', $filters['q']);
                $this->contains($search, 'o.payment_id', $filters['q'], 'or');
                $search->orWhereExists(function (Builder $event) use ($filters): void {
                    $event->selectRaw('1')->from('razorpay_payment_events as e')->whereColumn('e.razorpay_order_id', 'o.id');
                    $this->contains($event, 'e.reference', $filters['q']);
                });
            });
        }
        if (($filters['dateBy'] ?? null) === 'activity' || array_intersect_key($filters, array_flip(['event', 'source', 'email'])) !== []) {
            $query->whereExists(function (Builder $event) use ($filters): void {
                $event->selectRaw('1')->from('razorpay_payment_events as e')
                    ->leftJoin('email_outbox as m', 'm.id', '=', 'e.email_outbox_id')
                    ->whereColumn('e.razorpay_order_id', 'o.id');
                $this->filterEvent($event, $filters);
                $this->filterActivityReference($event, $filters);
            });
        }

        return $query;
    }

    private function paymentRows(array $filters): Builder
    {
        $query = $this->orders($filters)->select('o.*', 'w.name as workspace', 'p.name as plan', 'u.email as customer');
        $sort = $filters['sort'] ?? 'newest';
        $date = self::DATE_COLUMNS[$filters['dateBy'] ?? 'created'] ?? 'o.created_at';
        if (str_starts_with($sort, 'amount_')) {
            $query->orderBy('o.amount', $sort === 'amount_asc' ? 'asc' : 'desc');
        }

        return $query->orderBy($date, $sort === 'oldest' ? 'asc' : 'desc')->orderByDesc('o.id');
    }

    private function matchingActivities(array $filters): Builder
    {
        $query = DB::table('razorpay_payment_events as e')->join('razorpay_orders as o', 'o.id', '=', 'e.razorpay_order_id')
            ->join('organizations as w', 'w.id', '=', 'o.organization_id')->leftJoin('email_outbox as m', 'm.id', '=', 'e.email_outbox_id')
            ->whereIn('e.razorpay_order_id', $this->orders($filters)->select('o.id'));
        $this->filterEvent($query, $filters);
        $this->filterActivityReference($query, $filters);

        return $query;
    }

    private function activityRows(array $filters): Builder
    {
        $query = $this->matchingActivities($filters)->select('e.*', 'o.order_id', 'o.mode', 'o.currency', 'w.name as workspace',
            'm.status as email_status', 'm.sent_at as email_sent_at', 'm.attempts as email_attempts');
        $sort = $filters['sort'] ?? 'newest';
        if (str_starts_with($sort, 'amount_')) {
            $query->orderBy('o.amount', $sort === 'amount_asc' ? 'asc' : 'desc');
        }

        return $query->orderBy('e.created_at', $sort === 'oldest' ? 'asc' : 'desc')->orderByDesc('e.id');
    }

    private function filterEvent(Builder $query, array $filters): void
    {
        if (($filters['dateBy'] ?? null) === 'activity') {
            $this->dateRange($query, 'e.created_at', $filters);
        }
        if (isset($filters['event'])) {
            $query->where('e.type', $filters['event']);
        }
        if (isset($filters['source'])) {
            $query->where('e.source', $filters['source']);
        }
        if (isset($filters['email'])) {
            $filters['email'] === 'none' ? $query->whereNull('m.id') : $query->where('m.status', $filters['email']);
        }
    }

    private function filterActivityReference(Builder $query, array $filters): void
    {
        if (isset($filters['q'])) {
            $query->where(function (Builder $search) use ($filters): void {
                $this->contains($search, 'o.order_id', $filters['q']);
                $this->contains($search, 'o.payment_id', $filters['q'], 'or');
                $this->contains($search, 'e.reference', $filters['q'], 'or');
            });
        }
    }

    private function dateRange(Builder $query, string $column, array $filters): void
    {
        if (isset($filters['from'])) {
            $query->where($column, '>=', Carbon::parse($filters['from'], 'Asia/Kolkata')->startOfDay()->utc());
        }
        if (isset($filters['to'])) {
            $query->where($column, '<', Carbon::parse($filters['to'], 'Asia/Kolkata')->addDay()->startOfDay()->utc());
        }
    }

    private function contains(Builder $query, string $column, string $term, string $boolean = 'and'): void
    {
        $term = strtr(mb_strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']);
        $query->whereRaw("LOWER($column) LIKE ? ESCAPE '!'", ["%{$term}%"], $boolean);
    }

    private function presentPayment(object $row): array
    {
        return [
            'id' => $row->id, 'orderId' => $row->order_id, 'paymentId' => $row->payment_id,
            'workspace' => $row->workspace, 'plan' => $row->plan, 'customer' => $row->customer, 'amount' => (int) $row->amount,
            'currency' => $row->currency, 'mode' => $row->mode,
            'status' => match ($row->status) {
                'refunded' => 'Refunded', 'captured' => 'Captured', 'failed' => 'Failed', default => 'Pending',
            },
            'createdAt' => $this->iso($row->created_at), 'paidAt' => $this->iso($row->paid_at),
            'refundedAt' => $this->iso($row->refunded_at),
            'accessUntil' => $row->refunded_at ? null : $this->iso($row->access_until),
            'hasReceipt' => (bool) ($row->payment_id && ($row->paid_at || $row->refunded_at)),
        ];
    }

    private function presentActivity(object $row): array
    {
        return [
            'id' => $row->id, 'orderId' => $row->order_id, 'orderRecordId' => $row->razorpay_order_id,
            'workspace' => $row->workspace, 'mode' => $row->mode,
            'type' => $row->type, 'reference' => $row->reference, 'source' => $row->source,
            'reason' => $row->reason, 'amount' => $row->amount === null ? null : (int) $row->amount,
            'currency' => $row->currency, 'at' => $this->iso($row->created_at),
            'emailStatus' => $row->email_status, 'emailSentAt' => $this->iso($row->email_sent_at),
            'emailAttempts' => $row->email_attempts === null ? null : (int) $row->email_attempts,
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toISOString();
    }
}

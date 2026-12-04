<?php

namespace App\Http\Controllers;

use App\Admin\ConsoleAudit;
use App\Admin\ConsoleSettings;
use App\Auth\AdminConsoleSessions;
use App\Models\Organization;
use App\Models\Post;
use App\Models\RazorpayOrder;
use App\Models\SocialConnection;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\BillingPdf;
use App\Services\Billing\RazorpayAdminReport;
use App\Services\Billing\RazorpayPaymentHistory;
use App\Services\Billing\RazorpayReceipt;
use App\Social\PublishException;
use App\Social\Twitch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AdminManagementController
{
    public function __construct(private ConsoleSettings $settings, private ConsoleAudit $audit, private AdminConsoleSessions $sessions) {}

    public function settings(Request $request): JsonResponse
    {
        $settings = $this->settings->values();
        if (! $request->user()->is_super_admin) {
            $settings = array_intersect_key($settings, array_flip(['appName', 'refreshIntervalSec']));
        }
        $base = rtrim((string) config('postiz.frontend_url'), '/');

        return response()->json(['settings' => $settings, 'meta' => [
            'Privacy Policy' => $base.'/privacy-policy',
            'Terms of Service' => $base.'/terms',
            'User Data Deletion' => $base.'/data-deletion',
            'Signed Callback' => 'POST '.$base.'/api/integrations/facebook/data-deletion',
        ]]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'appName' => ['required', 'string', 'min:2', 'max:80'],
            'supportEmail' => ['nullable', 'required_if:tokenAlerts,true', 'email', 'max:254'],
            'refreshIntervalSec' => ['required', 'integer', 'between:5,300'],
            'autoRetry' => ['required', 'boolean'],
            'tokenAlerts' => ['required', 'boolean'],
            'strictOrigin' => ['required', 'boolean'],
            'revision' => ['required', 'integer', 'min:0'],
        ]);
        $revision = (int) $data['revision'];
        unset($data['revision']);
        $data['supportEmail'] ??= null;

        $updated = DB::transaction(function () use ($request, $data, $revision): array {
            $updated = $this->settings->save($data, $revision);
            $this->audit->record($request->user()->id, 'settings.updated');

            return $updated;
        }, attempts: 3);

        return response()->json($updated);
    }

    public function users(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['sometimes', 'in:all,active,pending'],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
        ]);
        $query = User::query()->select(['id', 'name', 'last_name', 'email', 'activated', 'is_super_admin', 'created_at'])
            ->with(['activeMemberships:id,user_id,organization_id,role', 'activeMemberships.organization:id,name']);
        if (($status = $data['status'] ?? 'all') !== 'all') {
            $query->where('activated', $status === 'active');
        }
        if ($search = $data['q'] ?? null) {
            $like = '%'.$search.'%';
            $query->where(fn (Builder $users) => $users->whereLike('name', $like)->orWhereLike('last_name', $like)
                ->orWhereLike('email', $like)->orWhereHas('activeMemberships.organization', fn (Builder $org) => $org->whereLike('name', $like)));
        }
        $page = $query->latest()->orderBy('id')->paginate(25);
        $operators = DB::table('admin_console_invitations')->whereIn('user_id', $page->getCollection()->modelKeys())
            ->whereNotNull('accepted_at')->pluck('user_id')->flip();
        $page->through(fn (User $user) => [
            'id' => $user->id, 'name' => trim($user->name.' '.$user->last_name), 'email' => $user->email,
            'status' => $user->activated ? 'Active' : 'Pending', 'createdAt' => $user->created_at?->toISOString(),
            'role' => $user->is_super_admin ? 'Super Admin' : ($operators->has($user->id) ? 'Console Operator' : 'User'),
            'workspaces' => $user->activeMemberships->map(fn ($membership) => [
                'id' => $membership->organization_id, 'name' => $membership->organization?->name, 'role' => $membership->role,
            ]),
        ]);

        return $this->page($page);
    }

    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        $user = User::query()->where('email', mb_strtolower(trim($data['email'])))->where('provider_name', 'LOCAL')
            ->where('activated', true)->where('is_super_admin', false)->first();
        abort_unless($user, 422, 'Choose an active local account that is eligible for console access.');
        $base = rtrim((string) config('postiz.admin_url'), '/');
        $scheme = parse_url($base, PHP_URL_SCHEME);
        abort_unless(filter_var($base, FILTER_VALIDATE_URL) && ($scheme === 'https' || ($scheme === 'http' && ! app()->isProduction())), 503, 'Configure the admin console URL before sending invitations.');
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);

        DB::transaction(function () use ($request, $user, $hash): void {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $existing = DB::table('admin_console_invitations')->where('user_id', $user->id)->first();
            abort_if($existing?->accepted_at || ($existing && now()->lt($existing->expires_at)), 409, 'The account has console access or a pending invitation.');
            DB::table('admin_console_invitations')->updateOrInsert(['user_id' => $user->id], [
                'issuer_id' => $request->user()->id, 'token_hash' => $hash,
                'expires_at' => now()->addDay(), 'accepted_at' => null,
            ]);
            $this->audit->record($request->user()->id, 'operator.invitation_created', $user->id);
        }, attempts: 3);
        try {
            Mail::raw("Accept your Socialite console invitation within 24 hours:\n{$base}/login#invite={$token}",
                fn ($message) => $message->to($user->email)->subject('Socialite console invitation'));
        } catch (Throwable) {
            DB::table('admin_console_invitations')->where('token_hash', $hash)->whereNull('accepted_at')->delete();
            abort(502, 'Could not deliver the invitation.');
        }

        return response()->json(['sent' => true], 201);
    }

    public function revokeOperator(Request $request, string $id): JsonResponse
    {
        DB::transaction(function () use ($request, $id): void {
            abort_unless(DB::table('admin_console_invitations')->where('user_id', $id)->delete(), 404);
            DB::table('admin_console_sessions')->where('user_id', $id)->delete();
            $this->audit->record($request->user()->id, 'operator.revoked', $id);
        }, attempts: 3);

        return response()->json(['revoked' => true]);
    }

    public function workspace(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'userId' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:8', 'max:500'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $actor = $request->user();
        abort_unless($this->sessions->credentials($actor->email, $data['password'])?->id === $actor->id, 422, 'Confirm your current password.');
        $target = User::query()->where('activated', true)->where('is_super_admin', false)->findOrFail($data['userId']);
        $membership = $target->activeMemberships()->where('organization_id', $id)->with('organization:id,name')->firstOrFail();
        $this->audit->record($actor->id, 'workspace.read_as_user', $id, $data['reason']);

        return response()->json([
            'workspace' => $membership->organization->name, 'role' => $membership->role, 'user' => $target->email,
            'channels' => SocialConnection::query()->where('organization_id', $id)->where('disabled', false)->count(),
            'posts' => Post::query()->where('organization_id', $id)->selectRaw('state, COUNT(*) as total')->groupBy('state')->pluck('total', 'state'),
        ]);
    }

    public function channels(Request $request): JsonResponse
    {
        $data = $request->validate(['provider' => ['nullable', 'string', 'max:64'], 'page' => ['sometimes', 'integer', 'between:1,10000']]);
        $query = SocialConnection::query()->whereHas('organization');
        $providers = (clone $query)->select('provider')->distinct()->orderBy('provider')->pluck('provider');
        if ($provider = $data['provider'] ?? null) {
            $query->where('provider', $provider);
        }
        $page = $query->with('organization:id,name')->latest('updated_at')->orderBy('id')
            ->paginate(25, ['id', 'organization_id', 'provider', 'custom_name', 'handle', 'disabled', 'refresh_needed', 'access_expires_at', 'updated_at',
                DB::raw('CASE WHEN access_token IS NOT NULL OR app_password IS NOT NULL THEN 1 ELSE 0 END AS has_credentials')])
            ->through(fn (SocialConnection $row) => [
                'id' => $row->id, 'provider' => $row->provider, 'name' => $row->custom_name, 'handle' => $row->handle,
                'workspace' => $row->organization?->name, 'expiresAt' => $row->access_expires_at?->toISOString(),
                'updatedAt' => $row->updated_at?->toISOString(),
                'liveCheck' => $row->provider === 'twitch' && ! $row->disabled && $row->has_credentials && app(Twitch::class)->enabled(),
                'status' => match (true) {
                    $row->disabled => 'Disabled',
                    ! $row->has_credentials, $row->refresh_needed, $row->access_expires_at?->isPast() => 'Reconnect required',
                    $row->access_expires_at?->lte(now()->addDays(7)) => 'Expiring soon',
                    default => 'Connected',
                },
            ]);

        return response()->json([...$this->pageData($page), 'providers' => $providers]);
    }

    public function verifyChannel(Request $request, string $id, Twitch $twitch): JsonResponse
    {
        $channel = SocialConnection::query()->whereHas('organization')->findOrFail($id);
        abort_unless($channel->provider === 'twitch' && $twitch->enabled(), 422, 'Live verification is unavailable for this channel.');
        try {
            $verified = $twitch->inspectAuthorization($channel);
        } catch (ConnectionException|PublishException) {
            abort(502, 'Twitch authorization could not be verified.');
        }
        $this->audit->record($request->user()->id, 'channel.authorization_checked', $channel->id);

        return response()->json(['verified' => $verified]);
    }

    public function razorpayPayments(Request $request, RazorpayAdminReport $report): JsonResponse
    {
        return $this->page($report->payments($report->filters($request)))->header('Cache-Control', 'private, no-store');
    }

    public function razorpayActivity(Request $request, RazorpayAdminReport $report): JsonResponse
    {
        return $this->page($report->activities($report->filters($request)))->header('Cache-Control', 'private, no-store');
    }

    public function razorpayAnalytics(Request $request, RazorpayAdminReport $report): JsonResponse
    {
        return response()->json($report->analytics($report->filters($request)))->header('Cache-Control', 'private, no-store');
    }

    public function razorpayReport(Request $request, RazorpayAdminReport $report, BillingPdf $pdf): Response
    {
        $filters = $report->filters($request);
        unset($filters['page']);
        $html = view('billing.razorpay-admin-report', $report->export($filters))->render();
        $response = $pdf->download($html, 'socialite-razorpay-report.pdf');
        $this->audit->record($request->user()->id, 'billing.razorpay_report_exported');

        return $response;
    }

    public function razorpayEvents(Request $request, string $id, RazorpayPaymentHistory $history): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);
        $order = RazorpayOrder::query()->findOrFail($id);

        return response()->json($history->timeline($order, forConsole: true))->header('Cache-Control', 'private, no-store');
    }

    public function razorpayReceipt(Request $request, string $id, RazorpayReceipt $receipt): Response
    {
        $order = RazorpayOrder::query()->findOrFail($id);
        $workspace = Organization::withTrashed()->findOrFail($order->organization_id)->name;

        $response = $receipt->download($order, $workspace);
        $this->audit->record($request->user()->id, 'billing.razorpay_receipt_read', $order->id);

        return $response;
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);
        $page = Subscription::query()->whereHas('organization')->with('organization:id,name')->latest('updated_at')->orderBy('id')
            ->paginate(25)->through(fn (Subscription $row) => [
                'id' => $row->id, 'workspace' => $row->organization?->name, 'tier' => $row->subscription_tier,
                'period' => $row->period, 'provider' => $row->payment_provider, 'cancelAt' => $row->cancel_at?->toISOString(),
                'stripeInvoices' => $row->payment_provider === 'stripe' && (bool) $row->customer_id,
            ]);

        return $this->page($page);
    }

    public function invoices(Request $request, string $id): JsonResponse
    {
        $filters = $request->validate(['after' => ['nullable', 'regex:/\Ain_[a-zA-Z0-9]+\z/', 'max:128']]);
        $subscription = Subscription::query()->whereHas('organization')->findOrFail($id);
        abort_unless($subscription->payment_provider === 'stripe' && preg_match('/\Acus_[a-zA-Z0-9]+\z/', (string) $subscription->customer_id), 422, 'This subscription has no linked Stripe customer.');
        $secret = (string) config('postiz.stripe_secret_key');
        abort_if($secret === '', 503, 'Stripe is unavailable for this installation.');
        $params = ['customer' => $subscription->customer_id, 'limit' => 25];
        if (! empty($filters['after'])) {
            $params['starting_after'] = $filters['after'];
        }
        try {
            $result = Http::withToken($secret)->connectTimeout(5)->timeout(15)->withoutRedirecting()
                ->get('https://api.stripe.com/v1/invoices', $params);
        } catch (ConnectionException) {
            abort(502, 'Could not reach Stripe.');
        }
        $items = $result->json('data');
        abort_unless($result->successful() && is_array($items), 502, 'Could not read Stripe invoices.');
        $this->audit->record($request->user()->id, 'billing.invoices_read', $subscription->id);

        $invoices = collect($items)->filter(fn ($row) => ($row['customer'] ?? null) === $subscription->customer_id)
            ->map(fn (array $row) => [
                'id' => $row['id'], 'number' => $row['number'] ?? null, 'status' => $row['status'] ?? null,
                'total' => $row['total'], 'currency' => $row['currency'], 'created' => $row['created'],
                'amountLabel' => $this->formatStripeAmount((int) $row['total'], (string) $row['currency']),
            ])->values();

        return response()->json(['items' => $invoices, 'nextCursor' => $result->json('has_more') ? ($invoices->last()['id'] ?? null) : null]);
    }

    private function formatStripeAmount(int $amount, string $currency): string
    {
        $zeroDecimal = ['bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];
        $decimals = in_array($currency, $zeroDecimal, true) ? 0 : (in_array($currency, ['bhd', 'jod', 'kwd', 'omr', 'tnd'], true) ? 3 : 2);

        return strtoupper($currency).' '.number_format($amount / (10 ** $decimals), $decimals, '.', ',');
    }

    private function page(LengthAwarePaginator $page): JsonResponse
    {
        return response()->json($this->pageData($page));
    }

    private function pageData(LengthAwarePaginator $page): array
    {
        return ['items' => $page->items(), 'page' => $page->currentPage(), 'pages' => $page->lastPage()];
    }
}

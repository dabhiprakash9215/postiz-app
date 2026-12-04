<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Subscription;
use App\Policies\MembershipPolicy;
use App\Services\Media\Credits;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class BillingController
{
    public const TIERS = [
        'STANDARD' => ['title' => 'Standard', 'channels' => 5, 'ai_images' => 50, 'ai_videos' => 5, 'clipping_minutes' => 30, 'price_monthly' => 29, 'price_yearly' => 278],
        'TEAM' => ['title' => 'Team', 'channels' => 10, 'ai_images' => 150, 'ai_videos' => 15, 'clipping_minutes' => 90, 'price_monthly' => 49, 'price_yearly' => 470],
        'PRO' => ['title' => 'Pro', 'channels' => 30, 'ai_images' => 400, 'ai_videos' => 40, 'clipping_minutes' => 240, 'price_monthly' => 99, 'price_yearly' => 950],
        'ULTIMATE' => ['title' => 'Ultimate', 'channels' => 10000, 'ai_images' => 1000, 'ai_videos' => 100, 'clipping_minutes' => 600, 'price_monthly' => 199, 'price_yearly' => 1910],
    ];

    public function current(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization');
        $subscription = Subscription::query()->where('organization_id', $organization->id)->first();

        return response()->json($subscription ? $this->present($subscription) : null);
    }

    public function check(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization');
        $secret = (string) config('postiz.stripe_secret_key');
        if ($secret !== '' && Str::startsWith($id, 'cs_')) {
            try {
                $res = Http::withToken($secret)->connectTimeout(5)->timeout(15)
                    ->get('https://api.stripe.com/v1/checkout/sessions/'.$id);
                if ($res->successful()) {
                    $status = $res->json('payment_status') === 'paid' || $res->json('status') === 'complete';

                    return response()->json(['status' => $status ? 1 : 0]);
                }
            } catch (ConnectionException) {
                // Fall back to DB check below.
            }
        }

        $exists = Subscription::query()->where('organization_id', $organization->id)->where('identifier', $id)->exists();

        return response()->json(['status' => $exists ? 1 : 0]);
    }

    public function isTrialFinished(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization');

        return response()->json(['finished' => ! $organization->is_trailing]);
    }

    public function finishTrial(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization');
        $organization->update(['is_trailing' => false, 'allow_trial' => false]);

        return response()->json(['finished' => true, 'requiresAction' => false]);
    }

    public function checkDiscount(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization');
        $coupon = Cache::get('postiz:billing:discount:'.$organization->id);

        return response()->json(['offer' => $coupon]);
    }

    public function applyDiscount(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization');
        Cache::forget('postiz:billing:discount:'.$organization->id);

        return response()->json(['applied' => true]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        return $this->createCheckout($request, embedded: false);
    }

    public function embedded(Request $request): JsonResponse
    {
        return $this->createCheckout($request, embedded: true);
    }

    public function sync(Request $request): JsonResponse
    {
        abort_if(config('postiz.razorpay_required'), 404);
        $data = $request->validate([
            'billing' => ['required', 'in:STANDARD,TEAM,PRO,ULTIMATE'],
            'period' => ['nullable', 'in:MONTHLY,YEARLY'],
        ]);
        $organization = $request->attributes->get('organization');
        $tier = self::TIERS[$data['billing']];

        $subscription = Subscription::query()->updateOrCreate(
            ['organization_id' => $organization->id],
            [
                'subscription_tier' => $data['billing'],
                'total_channels' => $tier['channels'],
                'period' => $data['period'] ?? 'MONTHLY',
                'payment_provider' => 'stripe',
                'cancel_at' => null,
            ]
        );

        return response()->json($this->present($subscription));
    }

    public function portal(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization');
        $subscription = Subscription::query()->where('organization_id', $organization->id)->first();
        $secret = (string) config('postiz.stripe_secret_key');

        if ($secret !== '' && $subscription?->customer_id) {
            try {
                $res = Http::withToken($secret)->asForm()->connectTimeout(5)->timeout(15)
                    ->post('https://api.stripe.com/v1/billing_portal/sessions', [
                        'customer' => $subscription->customer_id,
                        'return_url' => rtrim((string) config('postiz.frontend_url'), '/').'/billing',
                    ]);
                if ($res->successful() && is_string($res->json('url'))) {
                    return response()->json(['portal' => $res->json('url')]);
                }
            } catch (ConnectionException) {
                // Fall back to local billing URL below.
            }
        }

        return response()->json(['portal' => rtrim((string) config('postiz.frontend_url'), '/').'/billing']);
    }

    public function invoices(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization');
        $subscription = Subscription::query()->where('organization_id', $organization->id)->first();
        $secret = (string) config('postiz.stripe_secret_key');

        if ($secret !== '' && $subscription?->customer_id) {
            try {
                $res = Http::withToken($secret)->connectTimeout(5)->timeout(15)
                    ->get('https://api.stripe.com/v1/invoices', ['customer' => $subscription->customer_id, 'limit' => 24]);
                if ($res->successful()) {
                    return response()->json($res->json('data', []));
                }
            } catch (ConnectionException) {
                return response()->json([]);
            }
        }

        return response()->json([]);
    }

    public function renewal(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $subscription = Subscription::query()->where('organization_id', $request->attributes->get('organization')->id)->first();

        return response()->json([
            'renewalDate' => $subscription?->cancel_at?->toISOString() ?? $subscription?->updated_at?->copy()->addMonth()->toISOString(),
            'cancelAt' => $subscription?->cancel_at?->toISOString(),
        ]);
    }

    public function cancel(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $request->validate(['feedback' => ['nullable', 'string', 'max:2000']]);
        $subscription = Subscription::query()->where('organization_id', $request->attributes->get('organization')->id)->firstOrFail();
        $subscription->update(['cancel_at' => now()->addMonth()]);

        return response()->json(['cancelAt' => $subscription->cancel_at?->toISOString()]);
    }

    public function prorate(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate([
            'billing' => ['required', 'in:STANDARD,TEAM,PRO,ULTIMATE'],
            'period' => ['required', 'in:MONTHLY,YEARLY'],
        ]);
        $tier = self::TIERS[$data['billing']];
        $amount = $data['period'] === 'YEARLY' ? $tier['price_yearly'] : $tier['price_monthly'];

        return response()->json(['price' => $amount * 100, 'currency' => 'usd']);
    }

    public function charges(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        return response()->json([]);
    }

    public function grantedCredits(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $organization = $request->attributes->get('organization')->id;

        return response()->json([
            'credits' => Cache::get('postiz:billing:granted:'.$organization, []),
        ]);
    }

    public function grantCredits(Request $request, Credits $credits): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $data = $request->validate([
            'type' => ['required', 'in:ai_images,ai_videos,clipping_minutes'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
        $organization = $request->attributes->get('organization')->id;
        $credits->charge((string) Str::uuid(), $organization, $data['type'], -(int) $data['amount']);

        $history = Cache::get('postiz:billing:granted:'.$organization, []);
        $history[] = ['type' => $data['type'], 'amount' => (int) $data['amount'], 'grantedAt' => now()->toISOString()];
        Cache::put('postiz:billing:granted:'.$organization, $history, now()->addDays(90));

        return response()->json(['granted' => true, 'balance' => $credits->balance($organization, $data['type'])]);
    }

    public function refundCharges(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $request->validate(['chargeIds' => ['required', 'array']]);

        return response()->json(['refunded' => []]);
    }

    public function adminCancelSubscription(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $organization = $request->attributes->get('organization')->id;
        Subscription::query()->where('organization_id', $organization)->delete();

        return response()->json(['cancelled' => true]);
    }

    public function couponInfo(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $organization = $request->attributes->get('organization')->id;

        return response()->json(['coupon' => Cache::get('postiz:billing:discount:'.$organization)]);
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $data = $request->validate(['coupon' => ['required', 'string', 'max:64']]);
        $organization = $request->attributes->get('organization')->id;
        Cache::put('postiz:billing:discount:'.$organization, $data['coupon'], now()->addDays(30));

        return response()->json(['applied' => true, 'coupon' => $data['coupon']]);
    }

    public function cancelCoupon(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        Cache::forget('postiz:billing:discount:'.$request->attributes->get('organization')->id);

        return response()->json(['cancelled' => true]);
    }

    public function chatbaseRefundPreview(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);

        return response()->json(['eligible' => false, 'amount' => 0]);
    }

    public function chatbaseRefund(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);

        return response()->json(['refunded' => false]);
    }

    public function addSubscription(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $data = $request->validate(['subscription' => ['required', 'in:STANDARD,TEAM,PRO,ULTIMATE']]);
        $organization = $request->attributes->get('organization');
        $tier = self::TIERS[$data['subscription']];

        $subscription = Subscription::query()->updateOrCreate(
            ['organization_id' => $organization->id],
            [
                'subscription_tier' => $data['subscription'],
                'total_channels' => $tier['channels'],
                'period' => 'MONTHLY',
                'is_lifetime' => true,
            ]
        );

        return response()->json($this->present($subscription));
    }

    public function webhook(Request $request, string $provider = 'stripe'): JsonResponse
    {
        abort_if(config('postiz.razorpay_required'), 404);
        $raw = $request->getContent();
        $secret = (string) config('postiz.stripe_webhook_secret');
        if ($provider === 'stripe' && $secret !== '') {
            $header = (string) $request->header('Stripe-Signature');
            abort_unless($this->verifyStripeSignature($raw, $header, $secret), 400, 'Invalid Stripe signature');
        }

        $event = json_decode($raw, true);
        if (! is_array($event)) {
            return response()->json(['received' => true]);
        }

        $type = (string) ($event['type'] ?? '');
        $object = (array) ($event['data']['object'] ?? []);
        $orgId = $object['metadata']['organizationId'] ?? $object['client_reference_id'] ?? null;

        if (is_string($orgId) && Str::isUuid($orgId) && Organization::query()->whereKey($orgId)->exists()) {
            if (in_array($type, ['checkout.session.completed', 'customer.subscription.updated'], true)) {
                $tierName = strtoupper((string) ($object['metadata']['tier'] ?? 'PRO'));
                $tier = self::TIERS[$tierName] ?? self::TIERS['PRO'];
                Subscription::query()->updateOrCreate(
                    ['organization_id' => $orgId],
                    [
                        'subscription_tier' => isset(self::TIERS[$tierName]) ? $tierName : 'PRO',
                        'total_channels' => $tier['channels'],
                        'period' => strtoupper((string) ($object['metadata']['period'] ?? 'MONTHLY')) === 'YEARLY' ? 'YEARLY' : 'MONTHLY',
                        'identifier' => $object['subscription'] ?? $object['id'] ?? null,
                        'customer_id' => $object['customer'] ?? null,
                        'payment_provider' => $provider,
                        'cancel_at' => null,
                    ]
                );
            } elseif ($type === 'customer.subscription.deleted') {
                Subscription::query()->where('organization_id', $orgId)->delete();
            }
        }

        return response()->json(['received' => true]);
    }

    private function createCheckout(Request $request, bool $embedded): JsonResponse
    {
        abort_if(config('postiz.razorpay_required'), 404);
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate([
            'billing' => ['required', 'in:STANDARD,TEAM,PRO,ULTIMATE'],
            'period' => ['required', 'in:MONTHLY,YEARLY'],
        ]);
        $organization = $request->attributes->get('organization');
        $secret = (string) config('postiz.stripe_secret_key');
        abort_unless($secret !== '', 503, 'Stripe billing is not configured.');

        $frontend = rtrim((string) config('postiz.frontend_url'), '/');
        $params = [
            'mode' => 'subscription',
            'client_reference_id' => $organization->id,
            'metadata[organizationId]' => $organization->id,
            'metadata[tier]' => $data['billing'],
            'metadata[period]' => $data['period'],
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => 'usd',
            'line_items[0][price_data][unit_amount]' => ($data['period'] === 'YEARLY'
                ? self::TIERS[$data['billing']]['price_yearly']
                : self::TIERS[$data['billing']]['price_monthly']) * 100,
            'line_items[0][price_data][recurring][interval]' => $data['period'] === 'YEARLY' ? 'year' : 'month',
            'line_items[0][price_data][product_data][name]' => 'Postiz '.self::TIERS[$data['billing']]['title'],
        ];
        if ($embedded) {
            $params['ui_mode'] = 'embedded';
            $params['return_url'] = $frontend.'/billing?session_id={CHECKOUT_SESSION_ID}';
        } else {
            $params['success_url'] = $frontend.'/billing?check={CHECKOUT_SESSION_ID}';
            $params['cancel_url'] = $frontend.'/billing';
        }

        try {
            $res = Http::withToken($secret)->asForm()->connectTimeout(5)->timeout(15)
                ->post('https://api.stripe.com/v1/checkout/sessions', $params);
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not reach Stripe.'], 502);
        }
        abort_unless($res->successful(), 502, 'Stripe rejected checkout session creation.');

        return response()->json($embedded
            ? ['clientSecret' => $res->json('client_secret'), 'id' => $res->json('id')]
            : ['url' => $res->json('url'), 'id' => $res->json('id')]);
    }

    private function verifyStripeSignature(string $payload, string $header, string $secret): bool
    {
        $parts = [];
        foreach (explode(',', $header) as $segment) {
            [$k, $v] = array_pad(explode('=', trim($segment), 2), 2, '');
            if ($k !== '' && $v !== '') {
                $parts[$k] = $v;
            }
        }
        if (empty($parts['t']) || empty($parts['v1'])) {
            return false;
        }
        $expected = hash_hmac('sha256', $parts['t'].'.'.$payload, $secret);

        return hash_equals($expected, $parts['v1']);
    }

    private function present(Subscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'organizationId' => $subscription->organization_id,
            'subscriptionTier' => $subscription->subscription_tier,
            'totalChannels' => $subscription->total_channels,
            'period' => $subscription->period,
            'identifier' => $subscription->identifier,
            'isLifetime' => $subscription->is_lifetime,
            'cancelAt' => $subscription->cancel_at?->toISOString(),
            'createdAt' => $subscription->created_at?->toISOString(),
            'updatedAt' => $subscription->updated_at?->toISOString(),
        ];
    }

    private function assertSuperAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_super_admin, 403, 'Unauthorized');
    }
}

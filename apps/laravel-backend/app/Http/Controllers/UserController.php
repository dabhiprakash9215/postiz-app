<?php

namespace App\Http\Controllers;

use App\Auth\AuthCookies;
use App\Auth\OrganizationInvites;
use App\Auth\OrganizationApiKeys;
use App\Auth\SessionTokens;
use App\Models\OrganizationMembership;
use App\Models\Subscription;
use App\Models\User;
use App\Policies\MembershipPolicy;
use App\Services\Billing\RazorpayBilling;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UserController
{
    public function self(Request $request, OrganizationApiKeys $apiKeys, RazorpayBilling $billing): Response
    {
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $organization = $membership->organization;
        $razorpay = $billing->required();
        $payment = $razorpay ? $billing->activeOrder($organization->id) : null;
        $subscription = $razorpay ? null : Subscription::query()->where('organization_id', $organization->id)->first();
        $requiresPayment = $razorpay && ! $payment;

        return response()->json([
            'id' => $user->id,
            'email' => $user->email,
            'name' => $user->name,
            'lastName' => $user->last_name,
            'providerName' => $user->provider_name,
            'timezone' => $user->timezone,
            'timezoneName' => $user->timezone_name,
            'pictureId' => $user->picture_id,
            'activated' => $user->activated,
            'orgId' => $organization->id,
            'totalChannels' => $requiresPayment ? 0 : ($subscription?->total_channels ?? 10000),
            'tier' => $requiresPayment ? 'FREE' : ($subscription?->subscription_tier ?? 'ULTIMATE'),
            'billingProvider' => $razorpay ? 'razorpay' : null,
            'requiresPayment' => $requiresPayment,
            'billingAccessUntil' => $payment?->access_until?->toISOString(),
            'role' => $membership->role,
            'isLifetime' => (bool) ($subscription?->is_lifetime ?? false),
            'admin' => $user->is_super_admin,
            'impersonate' => false,
            'isTrailing' => ! $razorpay && $organization->is_trailing,
            'allowTrial' => ! $razorpay && $organization->allow_trial,
            'streakSince' => $organization->streak_since,
            'publicApi' => ! $requiresPayment && MembershipPolicy::mayManageTeam($membership) ? $apiKeys->getOrCreate($organization) : '',
            'publicApiMode' => 'organization-key',
        ])->header('Cache-Control', 'no-store');
    }

    public function rotateApiKey(Request $request, OrganizationApiKeys $apiKeys): Response
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $apiKeys->rotate($request->attributes->get('organization'));

        return response()->json(['rotated' => true])->header('Cache-Control', 'no-store');
    }

    public function organizations(Request $request): Response
    {
        $memberships = $request->user()->activeMemberships()->with('organization.subscription')
            ->orderBy('created_at')->orderBy('id')->get();

        return response()->json($memberships->map(static function (OrganizationMembership $membership): array {
            $sub = $membership->organization->subscription;

            return [
                'id' => $membership->organization_id,
                'name' => $membership->organization->name,
                'users' => [[
                    'id' => $membership->id,
                    'userId' => $membership->user_id,
                    'organizationId' => $membership->organization_id,
                    'role' => $membership->role,
                    'disabled' => $membership->disabled,
                ]],
                'subscription' => $sub ? [
                    'id' => $sub->id,
                    'subscriptionTier' => $sub->subscription_tier,
                    'totalChannels' => $sub->total_channels,
                    'period' => $sub->period,
                    'isLifetime' => $sub->is_lifetime,
                    'cancelAt' => $sub->cancel_at?->toISOString(),
                ] : null,
            ];
        }))->header('Cache-Control', 'no-store');
    }

    public function changeOrganization(Request $request, AuthCookies $cookies): Response
    {
        $data = $request->validate(['id' => ['required', 'uuid']]);
        abort_unless($request->user()->activeMemberships()->where('organization_id', $data['id'])->exists(), 403);

        return $cookies->set(response('', 200), 'showorg', $data['id']);
    }

    public function joinOrganization(Request $request, OrganizationInvites $invites): Response
    {
        return response()->json(['id' => $invites->accept($request->user(), $request->input('org'))]);
    }

    public function personal(Request $request): Response
    {
        $user = $request->user();

        return response()->json(['id' => $user->id, 'name' => $user->name, 'bio' => $user->bio, 'picture' => null]);
    }

    public function updatePersonal(Request $request): Response
    {
        $data = $request->validate([
            'fullname' => ['required', 'string', 'min:3', 'max:255'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
        $profile = ['name' => $data['fullname']] + array_intersect_key($data, ['bio' => true]);
        $request->user()->forceFill($profile)->save();

        return response('', 200);
    }

    public function timezone(Request $request): Response
    {
        $data = $request->validate(['timezoneName' => ['nullable', 'timezone:all']]);
        $request->user()->update(['timezone_name' => $data['timezoneName'] ?? null]);

        return response('', 200);
    }

    public function emailNotifications(Request $request): Response
    {
        $user = $request->user();

        return response()->json([
            'sendSuccessEmails' => $user->send_success_emails,
            'sendFailureEmails' => $user->send_failure_emails,
            'sendStreakEmails' => $user->send_streak_emails,
        ])->header('Cache-Control', 'no-store');
    }

    public function updateEmailNotifications(Request $request): Response
    {
        $data = $request->validate([
            'sendSuccessEmails' => ['required', 'boolean'],
            'sendFailureEmails' => ['required', 'boolean'],
            'sendStreakEmails' => ['required', 'boolean'],
        ]);
        $request->user()->forceFill([
            'send_success_emails' => $data['sendSuccessEmails'],
            'send_failure_emails' => $data['sendFailureEmails'],
            'send_streak_emails' => $data['sendStreakEmails'],
        ])->save();

        return response('', 200);
    }

    public function subscription(Request $request): Response
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization');
        $subscription = Subscription::query()->where('organization_id', $organization->id)->first();

        return response()->json([
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'subscriptionTier' => $subscription->subscription_tier,
                'totalChannels' => $subscription->total_channels,
                'period' => $subscription->period,
                'isLifetime' => $subscription->is_lifetime,
                'cancelAt' => $subscription->cancel_at?->toISOString(),
            ] : null,
        ]);
    }

    public function subscriptionTiers(): Response
    {
        return response()->json(BillingController::TIERS);
    }

    public function deleteAccountInfo(Request $request): Response
    {
        $user = $request->user();
        $orgIds = $user->activeMemberships()->pluck('organization_id')->all();
        $hasSubscription = Subscription::query()->whereIn('organization_id', $orgIds)->exists();
        $hasAdditionalMembers = OrganizationMembership::query()
            ->whereIn('organization_id', $orgIds)
            ->where('disabled', false)
            ->where('user_id', '!=', $user->id)
            ->exists();

        return response()->json([
            'hasSubscription' => $hasSubscription,
            'hasAdditionalMembers' => $hasAdditionalMembers,
        ]);
    }

    public function deleteAccount(Request $request, AuthCookies $cookies): Response
    {
        $user = $request->user();
        $orgIds = $user->activeMemberships()->pluck('organization_id')->all();
        abort_if(Subscription::query()->whereIn('organization_id', $orgIds)->exists(), 400, 'Cancel active subscriptions before deleting your account.');

        $user->delete();

        return $cookies->clear(response()->json(['deleted' => true]), 'auth', 'showorg', 'impersonate');
    }

    public function chatbaseToken(Request $request): Response
    {
        $secret = (string) env('CHATBASE_SECRET', '');
        if ($secret === '') {
            return response()->json(['token' => null]);
        }

        return response()->json(['token' => hash_hmac('sha256', $request->user()->id, $secret)]);
    }

    public function getImpersonate(Request $request): Response
    {
        abort_unless((bool) $request->user()?->is_super_admin, 403, 'Unauthorized');
        $q = trim((string) $request->query('name', ''));
        $users = User::query()
            ->when($q !== '', static fn ($query) => $query->whereLike('email', '%'.$q.'%')->orWhereLike('name', '%'.$q.'%'))
            ->limit(20)
            ->get(['id', 'email', 'name']);

        return response()->json($users);
    }

    public function setImpersonate(Request $request, SessionTokens $sessions, AuthCookies $cookies): Response
    {
        abort_unless((bool) $request->user()?->is_super_admin, 403, 'Unauthorized');
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $target = User::query()->where('activated', true)->findOrFail($data['id']);
        $token = $sessions->issue($target);
        abort_unless(is_string($token), 400, 'Could not impersonate user.');

        return $cookies->set(response()->json(['impersonating' => $target->id]), 'auth', $token);
    }

    public function switchUser(Request $request, SessionTokens $sessions, AuthCookies $cookies): Response
    {
        return $this->setImpersonate($request, $sessions, $cookies);
    }

    public function trackEvent(Request $request): Response
    {
        return response()->json(['ok' => true]);
    }
}

<?php

namespace App\Http\Middleware;

use App\Policies\MembershipPolicy;
use App\Services\Billing\RazorpayBilling;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePaidWorkspace
{
    public function __construct(private RazorpayBilling $billing) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->billing->allows($request->attributes->get('organization')->id)) {
            $membership = $request->attributes->get('membership');

            return response()->json([
                'message' => 'This workspace needs an active Socialite plan.',
                'canManageBillingUi' => $membership && MembershipPolicy::mayManageTeam($membership),
            ], 402);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Auth\AuthCookies;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SelectOrganization
{
    public function __construct(private AuthCookies $cookies) {}

    public function handle(Request $request, Closure $next): Response
    {
        $selected = $request->cookie('showorg') ?: $request->header('showorg');
        $memberships = $request->user()->activeMemberships()->with('organization');
        $membership = $selected
            ? $memberships->where('organization_id', $selected)->first()
            : $memberships->orderBy('created_at')->orderBy('id')->first();

        if (! $membership) {
            $response = response()->json(['message' => 'Forbidden'], 403);
            if ($selected) {
                $response->headers->set('reload', 'true');

                return $this->cookies->clear($response, 'showorg');
            }

            return $response;
        }

        $request->attributes->set('membership', $membership);
        $request->attributes->set('organization', $membership->organization);

        return $next($request);
    }
}

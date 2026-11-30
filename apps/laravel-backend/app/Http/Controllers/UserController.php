<?php

namespace App\Http\Controllers;

use App\Auth\AuthCookies;
use App\Auth\OrganizationInvites;
use App\Auth\OrganizationApiKeys;
use App\Models\OrganizationMembership;
use App\Policies\MembershipPolicy;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UserController
{
    public function self(Request $request, OrganizationApiKeys $apiKeys): Response
    {
        $user = $request->user();
        $membership = $request->attributes->get('membership');
        $organization = $membership->organization;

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
            'totalChannels' => 10000,
            'tier' => 'ULTIMATE',
            'role' => $membership->role,
            'isLifetime' => false,
            'admin' => $user->is_super_admin,
            'impersonate' => false,
            'isTrailing' => false,
            'allowTrial' => (bool) $organization->allow_trial,
            'streakSince' => $organization->streak_since,
            'publicApi' => MembershipPolicy::mayManageTeam($membership) ? $apiKeys->getOrCreate($organization) : '',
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
        $memberships = $request->user()->activeMemberships()->with('organization')
            ->orderBy('created_at')->orderBy('id')->get();

        return response()->json($memberships->map(static fn (OrganizationMembership $membership) => [
            'id' => $membership->organization_id,
            'name' => $membership->organization->name,
            'users' => [[
                'id' => $membership->id,
                'userId' => $membership->user_id,
                'organizationId' => $membership->organization_id,
                'role' => $membership->role,
                'disabled' => $membership->disabled,
            ]],
            'subscription' => null,
        ]))->header('Cache-Control', 'no-store');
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
}

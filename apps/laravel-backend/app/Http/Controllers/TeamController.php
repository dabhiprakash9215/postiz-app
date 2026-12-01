<?php

namespace App\Http\Controllers;

use App\Auth\OrganizationInvites;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Policies\MembershipPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class TeamController
{
    public function index(Request $request): Response
    {
        $actor = $request->attributes->get('membership');
        abort_unless(MembershipPolicy::mayManageTeam($actor), 403);

        $members = $actor->organization->memberships()->where('disabled', false)
            ->whereHas('user')->with('user:id,email')->orderBy('created_at')->get();

        return response()->json(['users' => $members->map(static fn (OrganizationMembership $member) => [
            'id' => $member->id,
            'role' => $member->role,
            'user' => ['id' => $member->user->id, 'email' => $member->user->email],
        ])]);
    }

    public function invite(Request $request, OrganizationInvites $invites): Response
    {
        $actor = $request->attributes->get('membership');
        abort_unless(MembershipPolicy::mayManageTeam($actor), 403);
        $data = $request->validate([
            'role' => ['required', 'in:ADMIN,USER'],
            'sendEmail' => ['required', 'boolean'],
            'email' => ['required_if:sendEmail,true', 'nullable', 'email', 'max:254'],
        ]);
        if ($data['sendEmail'] && ! config('postiz.auth_mail')) {
            return response()->json(['message' => 'Email delivery is disabled. Copy the invitation link instead.'], 422);
        }

        try {
            $url = $invites->issue($actor, $data['role'], $data['sendEmail'] ? $data['email'] : null);
        } catch (\Throwable $exception) {
            Log::warning('Organization invitation could not be sent', ['type' => $exception::class]);

            return response()->json(['message' => 'Could not send the invitation'], 503);
        }

        return response()->json(['url' => $url]);
    }

    public function addExistingMember(Request $request): Response
    {
        $actor = $request->attributes->get('membership');
        abort_unless(MembershipPolicy::mayManageTeam($actor), 403);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'role' => ['required', 'in:ADMIN,USER'],
        ]);

        $user = User::query()->where('email', mb_strtolower(trim($data['email'])))->firstOrFail();
        $membership = OrganizationMembership::query()->updateOrCreate(
            ['organization_id' => $actor->organization_id, 'user_id' => $user->id],
            ['role' => $data['role'], 'disabled' => false]
        );

        return response()->json([
            'id' => $membership->id,
            'role' => $membership->role,
            'user' => ['id' => $user->id, 'email' => $user->email],
        ], 201);
    }

    public function remove(Request $request, string $userId): Response
    {
        $current = $request->attributes->get('membership');
        abort_unless(MembershipPolicy::mayManageTeam($current), 403);

        DB::transaction(function () use ($current, $userId): void {
            $actor = OrganizationMembership::query()->whereHas('organization')->lockForUpdate()->findOrFail($current->id);
            abort_unless(MembershipPolicy::mayManageTeam($actor), 403);
            $member = $actor->organization->memberships()->where('user_id', $userId)->where('disabled', false)->lockForUpdate()->firstOrFail();
            abort_unless(MembershipPolicy::mayRemove($actor, $member->role), 403);
            $member->forceFill(['disabled' => true])->save();
        }, attempts: 3);

        return response('', 200);
    }

    public function shortlink(Request $request): Response
    {
        $organization = $request->attributes->get('organization');

        return response()->json(['shortlink' => $organization->shortlink ?: 'NO']);
    }

    public function updateShortlink(Request $request): Response
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['shortlink' => ['required', 'in:ASK,YES,NO']]);
        $organization = $request->attributes->get('organization');
        $organization->update(['shortlink' => $data['shortlink']]);

        return response()->json(['shortlink' => $organization->shortlink]);
    }
}

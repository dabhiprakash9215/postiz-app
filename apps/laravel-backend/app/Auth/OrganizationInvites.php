<?php

namespace App\Auth;

use App\Models\OrganizationMembership;
use App\Models\User;
use App\Policies\MembershipPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class OrganizationInvites
{
    public function issue(OrganizationMembership $issuer, string $role, ?string $email): string
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);

        DB::table('organization_invites')->insert([
            'token_hash' => $hash,
            'organization_id' => $issuer->organization_id,
            'issuer_id' => $issuer->user_id,
            'email' => $email,
            'role' => $role,
            'expires_at' => now()->addDays(2),
        ]);

        $frontend = rtrim((string) (config('postiz.frontend_url') ?: config('app.url')), '/');
        $url = "$frontend/?org=$token";

        if ($email !== null) {
            try {
                Mail::raw("Join your Postiz organization at $url", fn ($message) => $message->to($email)->subject('Join your Postiz organization'));
            } catch (\Throwable $exception) {
                DB::table('organization_invites')->where('token_hash', $hash)->delete();

                throw $exception;
            }
        }

        return $url;
    }

    public function accept(User $user, mixed $token): ?string
    {
        if (! is_string($token) || ! preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            return null;
        }

        return DB::transaction(function () use ($user, $token): ?string {
            $query = DB::table('organization_invites')->where('token_hash', hash('sha256', $token));
            $invite = $query->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $invite || ($invite->email !== null && strcasecmp($invite->email, $user->email) !== 0)) {
                return null;
            }

            $issuer = OrganizationMembership::query()->where('organization_id', $invite->organization_id)
                ->where('user_id', $invite->issuer_id)->where('disabled', false)
                ->whereHas('organization')->whereHas('user', fn ($query) => $query->where('activated', true))
                ->lockForUpdate()->first();
            if (! $issuer || ! MembershipPolicy::mayInvite($issuer, $invite->role)) {
                return null;
            }

            $membership = $user->memberships()->firstOrNew(['organization_id' => $invite->organization_id]);
            if (! $membership->exists || $membership->disabled) {
                $membership->forceFill(['role' => $invite->role, 'disabled' => false])->save();
            }

            $query->delete();

            return $invite->organization_id;
        }, attempts: 3);
    }
}

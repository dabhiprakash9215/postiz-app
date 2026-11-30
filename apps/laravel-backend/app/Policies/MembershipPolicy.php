<?php

namespace App\Policies;

use App\Models\OrganizationMembership;

class MembershipPolicy
{
    public const ADMIN_ROLES = ['SUPERADMIN', 'ADMIN'];

    public static function mayManageTeam(OrganizationMembership $actor): bool
    {
        return ! $actor->disabled && in_array($actor->role, self::ADMIN_ROLES, true);
    }

    /**
     * Every active member (user or admin) may connect their own Google account
     * for Calendar and Sheets. Each account stays private to the member who
     * connected it: nobody else, admins included, can see or use it.
     */
    public static function mayUseGoogleWorkspace(OrganizationMembership $actor): bool
    {
        return ! $actor->disabled;
    }

    public static function mayInvite(OrganizationMembership $actor, string $role): bool
    {
        return self::mayManageTeam($actor) && in_array($role, ['ADMIN', 'USER'], true);
    }

    public static function mayRemove(OrganizationMembership $actor, string $role): bool
    {
        return self::mayManageTeam($actor) && match ($role) {
            'USER' => true,
            'ADMIN' => $actor->role === 'SUPERADMIN',
            default => false,
        };
    }
}

<?php

namespace App\Policies;

use App\Models\OrganizationMembership;

class MembershipPolicy
{
    public static function mayManageTeam(OrganizationMembership $actor): bool
    {
        return ! $actor->disabled && in_array($actor->role, ['SUPERADMIN', 'ADMIN'], true);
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

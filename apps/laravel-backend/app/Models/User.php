<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['email', 'name', 'last_name', 'provider_name', 'timezone', 'timezone_name'];

    protected $hidden = ['password'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $casts = [
        'activated' => 'boolean',
        'is_super_admin' => 'boolean',
        'send_success_emails' => 'boolean',
        'send_failure_emails' => 'boolean',
        'send_streak_emails' => 'boolean',
    ];

    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    public function activeMemberships(): HasMany
    {
        return $this->memberships()->where('disabled', false)->whereHas('organization');
    }
}

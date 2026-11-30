<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organization extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['name', 'description'];

    protected $hidden = ['api_key', 'api_key_hash', 'api_key_ciphertext'];

    protected $casts = ['api_key_ciphertext' => 'encrypted'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }
}

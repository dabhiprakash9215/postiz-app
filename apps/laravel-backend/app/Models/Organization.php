<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organization extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['name', 'description', 'shortlink', 'is_trailing', 'allow_trial'];

    protected $hidden = ['api_key', 'api_key_hash', 'api_key_ciphertext'];

    protected $casts = ['api_key_ciphertext' => 'encrypted', 'is_trailing' => 'boolean', 'allow_trial' => 'boolean'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }
}

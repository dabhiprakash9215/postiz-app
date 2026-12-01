<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use HasUuids;

    protected $fillable = ['organization_id', 'name'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function connections(): HasMany
    {
        return $this->hasMany(SocialConnection::class, 'customer_id');
    }
}

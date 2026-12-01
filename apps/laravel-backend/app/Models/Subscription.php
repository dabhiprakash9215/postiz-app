<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Subscription extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected $fillable = [
        'organization_id',
        'subscription_tier',
        'total_channels',
        'period',
        'identifier',
        'customer_id',
        'payment_provider',
        'is_lifetime',
        'cancel_at',
    ];

    protected $casts = [
        'total_channels' => 'integer',
        'is_lifetime' => 'boolean',
        'cancel_at' => 'datetime',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

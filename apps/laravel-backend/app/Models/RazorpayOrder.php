<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RazorpayOrder extends Model
{
    use HasUuids;

    protected $fillable = [
        'organization_id', 'plan_code', 'mode', 'order_id', 'amount', 'currency', 'access_days',
        'payment_id', 'status', 'paid_at', 'access_until', 'refunded_at', 'created_by_user_id',
    ];

    protected $casts = [
        'amount' => 'integer',
        'access_days' => 'integer',
        'paid_at' => 'datetime',
        'access_until' => 'datetime',
        'refunded_at' => 'datetime',
    ];

    public function events(): HasMany
    {
        return $this->hasMany(RazorpayPaymentEvent::class);
    }
}

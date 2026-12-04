<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RazorpayPaymentEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['razorpay_order_id', 'type', 'reference', 'source', 'reason', 'amount', 'email_outbox_id'];

    protected $casts = ['amount' => 'integer'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function email(): BelongsTo
    {
        return $this->belongsTo(EmailOutbox::class, 'email_outbox_id');
    }
}

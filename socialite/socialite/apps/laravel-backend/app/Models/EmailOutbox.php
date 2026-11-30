<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class EmailOutbox extends Model
{
    use HasUuids;

    public const QUEUED = 'queued';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';

    public const TOP = 'top';
    public const BOTTOM = 'bottom';

    protected $table = 'email_outbox';

    protected $guarded = ['id'];

    protected $casts = [
        'attempts' => 'integer', 'available_at' => 'datetime', 'leased_until' => 'datetime', 'sent_at' => 'datetime',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function scopeDue(Builder $query): void
    {
        $query->where(function (Builder $due): void {
            $due->where(fn (Builder $queued) => $queued->where('status', self::QUEUED)->where('available_at', '<=', now()))
                ->orWhere(fn (Builder $expired) => $expired->where('status', self::SENDING)->where('leased_until', '<=', now()));
        });
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledPublishJob extends Model
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const FAILED = 'failed';
    public const PUBLISHED = 'published';

    protected $primaryKey = 'post_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['available_at' => 'datetime', 'leased_until' => 'datetime', 'attempts' => 'integer', 'pending_checks' => 'integer'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    public function scopeDue(Builder $query): void
    {
        $query->where(function (Builder $due): void {
            $due->where(function (Builder $query): void {
                $query->where('status', self::QUEUED)->where('available_at', '<=', now());
            })->orWhere(function (Builder $query): void {
                $query->where('status', self::RUNNING)->where('leased_until', '<=', now());
            });
        });
    }
}

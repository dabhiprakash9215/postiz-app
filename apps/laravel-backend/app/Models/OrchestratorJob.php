<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class OrchestratorJob extends Model
{
    use HasUuids;

    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    public const LIVE = [self::QUEUED, self::RUNNING];

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array', 'state' => 'array', 'attempts' => 'integer',
        'available_at' => 'datetime', 'leased_until' => 'datetime', 'finished_at' => 'datetime',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function scopeDue(Builder $query): void
    {
        // Compare with millisecond precision, like the stored times: a plain
        // now() binding drops them and hides a job started this second.
        $now = $this->fromDateTime(now());
        $query->where(function (Builder $due) use ($now): void {
            $due->where(fn (Builder $queued) => $queued->where('status', self::QUEUED)->where('available_at', '<=', $now))
                ->orWhere(fn (Builder $expired) => $expired->where('status', self::RUNNING)->where('leased_until', '<=', $now));
        });
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }
}

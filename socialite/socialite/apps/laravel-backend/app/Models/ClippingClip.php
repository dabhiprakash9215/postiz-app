<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClippingClip extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = ['start' => 'float', 'end' => 'float', 'trim_start' => 'integer', 'drafted_at' => 'datetime'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function clipping(): BelongsTo
    {
        return $this->belongsTo(Clipping::class);
    }
}

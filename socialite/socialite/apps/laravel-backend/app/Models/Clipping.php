<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Clipping extends Model
{
    use HasUuids, SoftDeletes;

    public const FINISHED = ['completed', 'failed'];

    protected $guarded = ['id'];

    protected $casts = ['integrations' => 'array', 'duration' => 'integer', 'max_clips' => 'integer'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function clips(): HasMany
    {
        return $this->hasMany(ClippingClip::class)->orderBy('start');
    }
}

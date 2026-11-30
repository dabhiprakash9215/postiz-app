<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One Gemini request: who made it, with which connection and quota project, and its token counts. */
class AiUsage extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'ai_usage';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $casts = ['created_at' => 'datetime'];
}

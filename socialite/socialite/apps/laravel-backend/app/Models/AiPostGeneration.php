<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A scheduled post whose content Gemini writes shortly before it publishes,
 * with the personal connection of the user who scheduled it.
 */
class AiPostGeneration extends Model
{
    use HasUuids;

    public const PENDING = 'pending';
    public const GENERATED = 'generated';
    // Gemini failed; the previous post's content was reused.
    public const FALLBACK = 'fallback';
    // Gemini failed and there was no previous post to reuse.
    public const FAILED = 'failed';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'generated_at' => 'datetime'];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(AiConnection::class, 'connection_id');
    }

    public function fallbackPost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'fallback_post_id');
    }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id, 'post_id' => $this->post_id, 'prompt' => $this->prompt, 'model' => $this->model,
            'status' => $this->status, 'error_category' => $this->error_category, 'last_error' => $this->last_error,
            'fallback_post_id' => $this->fallback_post_id, 'generated_at' => $this->generated_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}

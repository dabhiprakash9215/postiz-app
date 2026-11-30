<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiMessage extends Model
{
    use HasUuids;

    public const USER = 'user';
    public const MODEL = 'model';
    // Results of the agent's tool calls, sent back to Gemini as functionResponse parts.
    public const TOOL = 'tool';

    public const COMPLETE = 'complete';
    public const STREAMING = 'streaming';
    public const STOPPED = 'stopped';
    public const FAILED = 'error';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'parts' => 'array', 'attachments' => 'array', 'tool_calls' => 'array', 'tool_results' => 'array',
            'input_tokens' => 'integer', 'output_tokens' => 'integer', 'total_tokens' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'conversation_id');
    }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id, 'role' => $this->role, 'content' => $this->content, 'attachments' => $this->attachments ?? [],
            'tool_calls' => $this->tool_calls ?? [], 'tool_results' => $this->tool_results ?? [], 'status' => $this->status,
            'error_category' => $this->error_category, 'model' => $this->model, 'request_id' => $this->request_id,
            'usage' => ['input' => $this->input_tokens, 'output' => $this->output_tokens, 'total' => $this->total_tokens],
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One tool call of the AI agent, with its confirmation and execution state (audit log). */
class AiActionLog extends Model
{
    use HasUuids;

    // Read tool that ran without confirmation.
    public const EXECUTED = 'executed';
    public const PENDING = 'pending_confirmation';
    public const EXECUTING = 'executing';
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';
    // Arguments failed validation or the tool is not allowed for this user.
    public const REJECTED = 'rejected';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'arguments' => 'array', 'result' => 'array', 'requires_confirmation' => 'boolean',
            'expires_at' => 'datetime', 'confirmed_at' => 'datetime', 'executed_at' => 'datetime',
        ];
    }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id, 'tool' => $this->tool, 'arguments' => $this->arguments, 'status' => $this->status,
            'requires_confirmation' => $this->requires_confirmation, 'result' => $this->result, 'error' => $this->error,
            'expires_at' => $this->expires_at?->toISOString(), 'executed_at' => $this->executed_at?->toISOString(),
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GmailMessage extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = [
        'organization_id',
        'gmail_account_id',
        'gmail_message_id',
        'thread_id',
        'from_email',
        'from_name',
        'to_email',
        'subject',
        'snippet',
        'body_html',
        'body_text',
        'labels',
        'is_read',
        'has_attachments',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'labels' => 'array',
            'is_read' => 'boolean',
            'has_attachments' => 'boolean',
            'received_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(GmailAccount::class, 'gmail_account_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Post extends Model
{
    use HasUuids;

    public const INBOX_DELIVERED = 'INBOX_DELIVERED';

    protected $guarded = ['id'];

    protected $hidden = ['provider_upload_session'];

    protected $attributes = ['state' => 'DRAFT'];

    protected $casts = [
        'publish_date' => 'datetime',
        'published_at' => 'datetime',
        'publish_started_at' => 'datetime',
        'provider_write_started_at' => 'datetime',
        'provider_settings' => 'array',
        'provider_upload_session' => 'encrypted:array',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function publicationComplete(): bool
    {
        return in_array($this->state, ['PUBLISHED', self::INBOX_DELIVERED], true);
    }

    public function attachments(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, 'post_media')->withPivot('position', 'alt')->orderByPivot('position');
    }
}

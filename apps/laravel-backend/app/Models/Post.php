<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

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
        'delay' => 'integer',
        'interval_in_days' => 'integer',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_post_id');
    }

    /** The next comment of the chain (each comment points at the post before it). */
    public function child(): HasOne
    {
        return $this->hasOne(self::class, 'parent_post_id');
    }

    /** @return Collection<int, Post> the comments after this post, in publishing order */
    public function comments(bool $lock = false): Collection
    {
        $comments = new Collection;
        $parentId = $this->id;
        // Bounded by the number of values the composer accepts.
        while ($parentId !== null && $comments->count() < 100) {
            $query = self::query()->where('parent_post_id', $parentId);
            $comment = ($lock ? $query->lockForUpdate() : $query)->first();
            if ($comment) {
                $comments->push($comment);
            }
            $parentId = $comment?->id;
        }

        return $comments;
    }

    /** @return Collection<int, Post> the root first, then this post's ancestors down to its parent */
    public function ancestors(): Collection
    {
        $ancestors = new Collection;
        $post = $this;
        while ($post->parent_post_id !== null && $ancestors->count() < 100) {
            $post = self::query()->findOrFail($post->parent_post_id);
            $ancestors->prepend($post);
        }

        return $ancestors;
    }

    public function publicationComplete(): bool
    {
        return in_array($this->state, ['PUBLISHED', self::INBOX_DELIVERED], true);
    }

    public function attachments(): BelongsToMany
    {
        return $this->belongsToMany(Media::class, 'post_media')->withPivot('position', 'alt')->orderByPivot('position');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'post_tag');
    }

    public function reviewComments(): HasMany
    {
        return $this->hasMany(PostComment::class, 'post_id')->orderBy('created_at');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostComment extends Model
{
    use HasUuids;

    protected $fillable = [
        'post_id',
        'organization_id',
        'user_id',
        'parent_comment_id',
        'content',
        'resolved',
        'ip_address',
    ];

    protected $casts = ['resolved' => 'boolean'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}

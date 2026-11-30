<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Webhook extends Model
{
    use HasUuids, SoftDeletes;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function integrations(): BelongsToMany
    {
        return $this->belongsToMany(SocialConnection::class, 'webhook_integrations');
    }

    /** Webhooks without channels fire for every channel of the organization. */
    public function scopeForChannel(Builder $query, string $socialConnectionId): void
    {
        $query->where(fn (Builder $webhooks) => $webhooks->whereDoesntHave('integrations')
            ->orWhereHas('integrations', fn (Builder $channels) => $channels->whereKey($socialConnectionId)));
    }
}

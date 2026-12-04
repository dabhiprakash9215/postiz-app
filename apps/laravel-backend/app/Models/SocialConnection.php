<?php

namespace App\Models;

use App\Social\DirectChannels;
use App\Social\X;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialConnection extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['app_password', 'access_token', 'refresh_token', 'additional_settings'];

    protected $casts = [
        'app_password' => 'encrypted', 'access_token' => 'encrypted', 'refresh_token' => 'encrypted',
        'additional_settings' => 'encrypted:array', 'posting_times' => 'array',
        'access_expires_at' => 'datetime', 'publish_blocked_until' => 'datetime', 'disabled' => 'boolean', 'provider_data' => 'array',
        'refresh_needed' => 'boolean', 'in_between_steps' => 'boolean',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function scopeConnected(Builder $query): void
    {
        $query->where(function (Builder $connections): void {
            $connections->where(fn (Builder $bluesky) => $bluesky->where('provider', 'bluesky')->whereNotNull('app_password'))
                ->orWhere(fn (Builder $token) => $token->whereIn('provider', ['mastodon', ...DirectChannels::identifiers()])->whereNotNull('access_token'));
        });
    }

    public function canPublish(): bool
    {
        return ! $this->disabled && match ($this->provider) {
            'bluesky' => $this->getRawOriginal('app_password') !== null,
            default => in_array($this->provider, ['mastodon', ...DirectChannels::identifiers()], true)
                && $this->getRawOriginal('access_token') !== null,
        };
    }

    public function exceedsPostLimit(string $text, bool $withImages = false): bool
    {
        return match ($this->provider) {
            'mastodon' => mb_strlen($text, 'UTF-8') > 500,
            'discord' => strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2 > 2000,
            'linkedin', 'linkedin-page' => strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2 > 3000,
            'telegram' => mb_strlen($text, 'UTF-8') > ($withImages ? 1024 : 4096),
            'slack' => mb_strlen($text, 'UTF-8') > 4000,
            'threads' => mb_strlen($text, 'UTF-8') > 500,
            'x' => X::exceedsStandardPostLimit($text),
            'reddit' => mb_strlen($text, 'UTF-8') > 15000,
            'pinterest' => mb_strlen($text, 'UTF-8') > 500,
            'tumblr' => mb_strlen($text, 'UTF-8') > 15000,
            'youtube' => strlen($text) > 5000 || strpbrk($text, '<>') !== false,
            'tiktok' => false,
            'lemmy' => mb_strlen($text, 'UTF-8') > 10000,
            'twitch', 'kick' => mb_strlen($text, 'UTF-8') > 500,
            'vk' => mb_strlen($text, 'UTF-8') > 2048,
            'gmb' => mb_strlen($text, 'UTF-8') > 1500,
            'whop' => mb_strlen($text, 'UTF-8') > 15000,
            'wrapcast' => strlen($text) > 320,
            'moltbook' => mb_strlen($text, 'UTF-8') > 15000,
            'facebook' => mb_strlen($text, 'UTF-8') > 15000,
            'instagram', 'instagram-standalone' => mb_strlen($text, 'UTF-8') > 2200,
            'devto', 'hashnode', 'wordpress', 'listmonk' => mb_strlen($text, 'UTF-8') > 15000,
            default => strlen($text) > 3000 || preg_match_all('/\X/u', $text) > 300,
        };
    }

    public function limitMessage(bool $withImages = false): string
    {
        return match ($this->provider) {
            'mastodon' => 'Mastodon posts must be 500 characters or fewer in this pilot.',
            'discord' => 'Discord messages must be 2000 characters or fewer.',
            'linkedin', 'linkedin-page' => 'LinkedIn posts must be 3000 characters or fewer.',
            'telegram' => $withImages ? 'Telegram image captions must be 1024 characters or fewer.' : 'Telegram messages must be 4096 characters or fewer.',
            'slack' => 'Slack messages must be 4000 characters or fewer.',
            'threads' => 'Threads posts must be 500 characters or fewer.',
            'x' => 'X posts must fit within the standard 280-character limit.',
            'reddit' => 'Reddit post bodies must be 15000 characters or fewer.',
            'pinterest' => 'Pinterest descriptions must be 500 characters or fewer.',
            'tumblr' => 'Tumblr posts must be 15000 characters or fewer.',
            'youtube' => 'YouTube descriptions must fit within 5000 bytes and cannot contain angle brackets.',
            'lemmy' => 'Lemmy post bodies must be 10000 characters or fewer.',
            'twitch', 'kick' => 'Chat messages must be 500 characters or fewer.',
            'vk' => 'VK wall posts must be 2048 characters or fewer.',
            'gmb' => 'Google Business Profile updates must be 1500 characters or fewer.',
            'whop' => 'Whop forum posts must be 15000 characters or fewer.',
            'wrapcast' => 'Farcaster cast text must fit within 320 bytes.',
            'moltbook' => 'Moltbook post bodies must be 15000 characters or fewer.',
            'facebook' => 'Facebook Page posts must be 15000 characters or fewer.',
            'instagram', 'instagram-standalone' => 'Instagram captions must be 2200 characters or fewer.',
            'devto', 'hashnode', 'wordpress', 'listmonk' => 'Article and campaign bodies must be 15000 characters or fewer.',
            default => 'Bluesky posts must be 300 characters or fewer.',
        };
    }
}

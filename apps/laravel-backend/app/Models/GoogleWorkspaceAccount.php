<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/** A Google account connected for Google Calendar and Google Sheets sync. */
class GoogleWorkspaceAccount extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = [
        'organization_id',
        'user_id',
        'email',
        'name',
        'picture',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'calendar_enabled',
        'calendar_id',
        'sheets_enabled',
        'spreadsheet_id',
        'spreadsheet_url',
        'last_error',
        'last_synced_at',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected $attributes = [
        'calendar_enabled' => true,
        'calendar_id' => 'primary',
        'sheets_enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'calendar_enabled' => 'boolean',
            'sheets_enabled' => 'boolean',
            'drive_granted' => 'boolean',
            'token_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    /**
     * Accounts whose owner is still an active member of the organization. A
     * disabled or removed owner's account stops syncing and reminding at
     * once, without waiting for anyone to disconnect it.
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereExists(fn ($membership) => $membership->from('organization_user')
            ->whereColumn('organization_user.user_id', 'google_workspace_accounts.user_id')
            ->whereColumn('organization_user.organization_id', 'google_workspace_accounts.organization_id')
            ->where('organization_user.disabled', false));
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function setRawTokens(string $accessToken, ?string $refreshToken = null): void
    {
        $this->access_token = Crypt::encryptString($accessToken);
        if ($refreshToken !== null && $refreshToken !== '') {
            $this->refresh_token = Crypt::encryptString($refreshToken);
        }
    }

    public function getDecryptedAccessToken(): string
    {
        return Crypt::decryptString($this->access_token);
    }

    public function getDecryptedRefreshToken(): ?string
    {
        return $this->refresh_token ? Crypt::decryptString($this->refresh_token) : null;
    }
}

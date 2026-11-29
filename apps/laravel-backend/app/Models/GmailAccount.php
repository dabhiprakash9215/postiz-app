<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class GmailAccount extends Model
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
        'last_history_id',
        'last_synced_at',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(GmailMessage::class);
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

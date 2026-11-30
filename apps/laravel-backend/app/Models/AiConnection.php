<?php

namespace App\Models;

use App\Ai\CredentialCipher;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A user's personal Gemini credential: an OAuth grant (with the Google Cloud
 * quota project it bills) or a Gemini API key. Private to its user.
 */
class AiConnection extends Model
{
    use HasUuids;

    public const GEMINI = 'gemini';
    public const OAUTH = 'oauth';
    public const API_KEY = 'api_key';

    public const NOT_CONNECTED = 'NOT_CONNECTED';
    public const CONNECTING = 'CONNECTING';
    public const CONNECTED = 'CONNECTED';
    public const EXPIRED = 'EXPIRED';
    public const INVALID_CREDENTIALS = 'INVALID_CREDENTIALS';
    public const PERMISSION_REQUIRED = 'PERMISSION_REQUIRED';
    public const QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';
    public const BILLING_REQUIRED = 'BILLING_REQUIRED';
    public const ERROR = 'ERROR';

    /** Statuses that need the user to act before the connection works again. */
    public const BROKEN = [self::EXPIRED, self::INVALID_CREDENTIALS, self::PERMISSION_REQUIRED, self::BILLING_REQUIRED];

    protected $guarded = ['id'];

    protected $hidden = ['api_key', 'access_token', 'refresh_token'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'key_version' => 'integer',
            'token_expires_at' => 'datetime',
            'data_consent_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether requests may be sent with this connection. A quota or rate
     * limit is temporary, so it does not block the next attempt; a connection
     * that never passed its generation test (connected_at is null) does.
     */
    public function isUsable(): bool
    {
        return $this->connected_at !== null && in_array($this->status, [self::CONNECTED, self::QUOTA_EXCEEDED, self::ERROR], true);
    }

    /** Encrypts a credential column; the row id and column are bound into the ciphertext. */
    public function setSecret(string $column, ?string $value): void
    {
        $this->id ??= (string) Str::uuid();
        $cipher = app(CredentialCipher::class);
        $this->{$column} = $value === null || $value === '' ? null : $cipher->encrypt($value, $this->context($column));
        $this->key_version = $cipher->currentVersion();
    }

    public function secret(string $column): ?string
    {
        $stored = $this->{$column};

        return $stored ? app(CredentialCipher::class)->decrypt($stored, $this->context($column)) : null;
    }

    private function context(string $column): string
    {
        return 'ai_connections:'.$this->id.':'.$column;
    }

    /** What the dashboard may see: never a token or the full key. */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'auth_type' => $this->auth_type,
            'status' => $this->status,
            'status_message' => $this->status_message,
            'google_email' => $this->google_email,
            'api_key_hint' => $this->api_key_hint ? '****'.$this->api_key_hint : null,
            'quota_project_id' => $this->quota_project_id,
            'selected_model' => $this->selected_model,
            'is_active' => $this->is_active,
            'usable' => $this->isUsable(),
            'scopes' => $this->scopes ? explode(' ', $this->scopes) : [],
            'connected_at' => $this->connected_at?->toISOString(),
            'last_verified_at' => $this->last_verified_at?->toISOString(),
            'last_used_at' => $this->last_used_at?->toISOString(),
        ];
    }
}

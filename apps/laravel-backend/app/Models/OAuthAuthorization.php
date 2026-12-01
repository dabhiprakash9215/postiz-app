<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OAuthAuthorization extends Model
{
    use HasUuids;

    protected $table = 'oauth_authorizations';

    protected $fillable = [
        'oauth_app_id',
        'organization_id',
        'user_id',
        'scopes',
        'access_token_hash',
        'refresh_token_hash',
        'expires_at',
        'revoked_at',
    ];

    protected $hidden = ['access_token_hash', 'refresh_token_hash'];

    protected $casts = [
        'scopes' => 'array',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function app(): BelongsTo
    {
        return $this->belongsTo(OAuthApp::class, 'oauth_app_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

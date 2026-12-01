<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OAuthApp extends Model
{
    use HasUuids;

    protected $table = 'oauth_apps';

    protected $fillable = [
        'organization_id',
        'name',
        'description',
        'picture',
        'client_id',
        'client_secret_hash',
        'redirect_uris',
        'is_dynamic',
    ];

    protected $hidden = ['client_secret_hash'];

    protected $casts = [
        'redirect_uris' => 'array',
        'is_dynamic' => 'boolean',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function authorizations(): HasMany
    {
        return $this->hasMany(OAuthAuthorization::class, 'oauth_app_id');
    }
}

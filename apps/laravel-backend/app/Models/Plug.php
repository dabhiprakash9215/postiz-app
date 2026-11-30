<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Plug extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = ['data' => 'array', 'activated' => 'boolean'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    /** The saved [{name, value}] fields as name => value, like NestJS processPlugs. */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->data ?? [] as $field) {
            if (is_array($field) && is_string($field['name'] ?? null)) {
                $fields[$field['name']] = $field['value'] ?? null;
            }
        }

        return $fields;
    }
}

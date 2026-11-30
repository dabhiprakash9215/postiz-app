<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AutoPost extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'autoposts';

    protected $guarded = ['id'];

    protected $casts = [
        'on_slot' => 'boolean', 'sync_last' => 'boolean', 'active' => 'boolean',
        'add_picture' => 'boolean', 'generate_content' => 'boolean', 'integrations' => 'array',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.v';
}

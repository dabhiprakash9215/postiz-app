<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Credit extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = ['credits' => 'integer'];

    protected $dateFormat = 'Y-m-d H:i:s.v';
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ExistingPlugData extends Model
{
    use HasUuids;

    protected $table = 'existing_plug_data';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';
}

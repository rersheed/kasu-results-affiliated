<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ResultPrint extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['params' => 'array', 'is_draft' => 'boolean'];
}

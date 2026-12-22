<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UploadBatch extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['errors' => 'array', 'payload' => 'array', 'context' => 'array'];
}

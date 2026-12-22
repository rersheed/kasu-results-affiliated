<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SemesterWindow extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['opens_on' => 'date', 'deadline' => 'date'];
}

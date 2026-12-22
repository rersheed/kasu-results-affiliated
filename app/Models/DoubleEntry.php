<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DoubleEntry extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['ca' => 'float', 'exam' => 'float', 'total' => 'float'];

    public function user()
    {
        return $this->belongsTo(User::class, 'entered_by');
    }
}

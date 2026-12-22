<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ElectiveRule extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function curriculum()
    {
        return $this->belongsTo(Curriculum::class);
    }
}

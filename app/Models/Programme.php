<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Programme extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function courses()
    {
        return $this->hasMany(Course::class);
    }

    public function curricula()
    {
        return $this->hasMany(Curriculum::class);
    }

    public function schools()
    {
        return $this->belongsToMany(School::class)->withPivot('active');
    }
}

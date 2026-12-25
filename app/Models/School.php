<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class School extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = ['allow_extra_users' => 'boolean', 'letters_enabled' => 'boolean', 'letters_enabled_at' => 'datetime'];

    public function programmes()
    {
        return $this->belongsToMany(Programme::class)->withPivot('active');
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }
}

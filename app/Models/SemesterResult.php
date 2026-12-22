<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SemesterResult extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['outstanding' => 'array', 'gpa' => 'float', 'cgpa' => 'float', 'twp' => 'float', 'ctwp' => 'float'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }
}

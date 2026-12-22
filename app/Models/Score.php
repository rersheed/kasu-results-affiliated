<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Score extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['ca' => 'float', 'exam' => 'float', 'total' => 'float', 'grade_point' => 'float'];

    public function registration()
    {
        return $this->belongsTo(CourseRegistration::class, 'course_registration_id');
    }

    public function amendments()
    {
        return $this->hasMany(ScoreAmendment::class);
    }
}

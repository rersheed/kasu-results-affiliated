<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourseRegistration extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['is_carry_over' => 'boolean'];

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function session()
    {
        return $this->belongsTo(AcademicSession::class, 'academic_session_id');
    }

    public function score()
    {
        return $this->hasOne(Score::class);
    }

    public function doubleEntries()
    {
        return $this->hasMany(DoubleEntry::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A course (by code, in a programme) a school result officer may enter scores for in one session. */
class SchoolOfficerCourse extends Model
{
    protected $guarded = ['id'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function programme()
    {
        return $this->belongsTo(Programme::class);
    }

    public function session()
    {
        return $this->belongsTo(AcademicSession::class, 'academic_session_id');
    }
}

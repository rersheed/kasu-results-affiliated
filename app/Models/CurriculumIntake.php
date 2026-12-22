<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Which curriculum the class that entered a programme in a session follows. */
class CurriculumIntake extends Model
{
    protected $guarded = ['id'];

    public function programme()
    {
        return $this->belongsTo(Programme::class);
    }

    public function entrySession()
    {
        return $this->belongsTo(AcademicSession::class, 'entry_session_id');
    }

    public function curriculum()
    {
        return $this->belongsTo(Curriculum::class);
    }
}

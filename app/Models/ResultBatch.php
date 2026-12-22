<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ResultBatch extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['submitted_at' => 'datetime', 'approved_at' => 'datetime'];

    public function school()
    {
        return $this->belongsTo(School::class);
    }

    public function programme()
    {
        return $this->belongsTo(Programme::class);
    }

    public function session()
    {
        return $this->belongsTo(AcademicSession::class, 'academic_session_id');
    }

    public function getSemesterNoAttribute(): int
    {
        return ($this->level - 1) * 2 + $this->semester;
    }

    /** Semester 4 (Diploma 2, Semester 2) belongs to KASU. */
    public function isKasuOwned(): bool
    {
        return $this->level == 2 && $this->semester == 2;
    }
}

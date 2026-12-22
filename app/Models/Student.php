<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Student extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = ['dob' => 'date', 'final_cgpa' => 'float'];

    protected $appends = ['full_name'];

    /** Personal details any school or KASU admin can edit (the single form and the Excel update use these). */
    public const PERSONAL_FIELDS = ['surname', 'other_names', 'sex', 'dob', 'phone', 'email', 'state', 'lga'];

    public static function personalRules(): array
    {
        return [
            'surname' => 'required|string|max:80', 'other_names' => 'required|string|max:120',
            'sex' => 'nullable|in:M,F', 'dob' => 'required|date|before:today', 'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150', 'state' => 'nullable|string|max:80', 'lga' => 'nullable|string|max:80',
        ];
    }

    public function getFullNameAttribute(): string
    {
        return strtoupper($this->surname).', '.$this->other_names;
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }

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

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function registrations()
    {
        return $this->hasMany(CourseRegistration::class);
    }

    public function semesterResults()
    {
        return $this->hasMany(SemesterResult::class);
    }
}

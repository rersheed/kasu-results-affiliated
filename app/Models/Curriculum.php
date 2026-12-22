<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The courses of a programme for all four semesters (D1 S1, D1 S2, D2 S1, D2 S2).
 * Each intake follows one curriculum; students keep it for their whole programme.
 */
class Curriculum extends Model
{
    protected $table = 'curricula';

    protected $guarded = ['id'];

    public const STATUSES = ['draft', 'active', 'retired'];

    public function programme()
    {
        return $this->belongsTo(Programme::class);
    }

    public function courses()
    {
        return $this->hasMany(Course::class);
    }

    public function electiveRules()
    {
        return $this->hasMany(ElectiveRule::class);
    }

    public function intakes()
    {
        return $this->hasMany(CurriculumIntake::class);
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The curriculum an intake follows, if KASU has mapped one. */
    public static function forIntake(int $programmeId, int $entrySessionId): ?self
    {
        $id = CurriculumIntake::where(['programme_id' => $programmeId, 'entry_session_id' => $entrySessionId])->value('curriculum_id');

        return $id ? static::find($id) : null;
    }

    public function hasRegistrations(): bool
    {
        return CourseRegistration::whereIn('course_id', $this->courses()->select('id'))->exists();
    }

    /** Why the course list cannot be changed at all, or null if it can. */
    public function lockReason(): ?string
    {
        return $this->status === 'retired' ? 'This curriculum is retired. Activate it again to make changes.' : null;
    }

    public function ruleFor(int $level, int $semester): ?ElectiveRule
    {
        return $this->electiveRules->first(fn ($r) => (int) $r->level === $level && (int) $r->semester === $semester);
    }

    /** Duplicate all four semesters and the elective rules into a new draft. */
    public function copyAs(string $name, ?int $userId = null): self
    {
        return DB::transaction(function () use ($name, $userId) {
            $copy = static::create([
                'programme_id' => $this->programme_id, 'name' => $name,
                'notes' => 'Copied from '.$this->name.'.', 'status' => 'draft', 'created_by' => $userId,
            ]);
            foreach ($this->courses as $c) {
                $copy->courses()->create($c->only(['programme_id', 'code', 'title', 'credit_units', 'level', 'semester', 'type']));
            }
            foreach ($this->electiveRules as $r) {
                $copy->electiveRules()->create($r->only(['level', 'semester', 'min_units', 'max_units']));
            }

            return $copy;
        });
    }

    public static function noneMessage(Programme $programme, AcademicSession $entry): string
    {
        return 'No curriculum is set for the '.$entry->name.' intake of '.$programme->code.'. Ask KASU to assign one.';
    }
}

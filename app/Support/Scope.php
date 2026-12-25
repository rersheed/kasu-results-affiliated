<?php

namespace App\Support;

use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Programme;
use App\Models\ResultBatch;
use App\Models\School;
use App\Models\Student;
use App\Services\SemesterPlanner;
use Illuminate\Http\Request;

/**
 * The filter context shared by score entry, approvals and result screens:
 * school, programme, session, level (Diploma 1 or 2) and semester (1 or 2).
 */
class Scope
{
    public function __construct(
        public School $school,
        public Programme $programme,
        public AcademicSession $session,
        public int $level,
        public int $semester,
    ) {}

    public static function fromRequest(Request $request, bool $required = true): ?self
    {
        return static::fromArray($request->user(), $request->all(), $required);
    }

    /** Build the scope from saved values (e.g. an Excel import's context), with the same access checks. */
    public static function fromArray(\App\Models\User $user, array $input, bool $required = true): ?self
    {
        $int = fn ($k) => (int) ($input[$k] ?? 0);
        $data = [
            'school_id' => $user->isSchool() ? (int) $user->school_id : $int('school_id'),
            'programme_id' => $int('programme_id'),
            'session_id' => $int('session_id'),
            'level' => $int('level'),
            'semester' => $int('semester'),
        ];
        if (! $data['school_id'] || ! $data['programme_id'] || ! $data['session_id'] || ! in_array($data['level'], [1, 2]) || ! in_array($data['semester'], [1, 2])) {
            if ($required) {
                abort(422, 'Choose a college, programme, session, level and semester.');
            }

            return null;
        }
        if (! $user->canAccessSchool($data['school_id'])) {
            abort(403);
        }

        return new self(
            School::findOrFail($data['school_id']),
            Programme::findOrFail($data['programme_id']),
            AcademicSession::findOrFail($data['session_id']),
            $data['level'],
            $data['semester'],
        );
    }

    public function params(): array
    {
        return [
            'school_id' => $this->school->id, 'programme_id' => $this->programme->id,
            'session_id' => $this->session->id, 'level' => $this->level, 'semester' => $this->semester,
        ];
    }

    public function batch(): ResultBatch
    {
        return SemesterPlanner::batch($this->school->id, $this->programme->id, $this->session->id, $this->level, $this->semester);
    }

    /** Students of this school and programme registered in the session at this level. */
    public function studentsQuery()
    {
        return Student::where('school_id', $this->school->id)
            ->where('programme_id', $this->programme->id)
            ->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $this->session->id)->where('level', $this->level))
            ->whereNotIn('status', ['withdrawn', 'deferred'])
            ->orderBy('surname')->orderBy('other_names');
    }

    public function registrationsQuery()
    {
        return CourseRegistration::where('academic_session_id', $this->session->id)
            ->where('semester', $this->semester)
            ->whereIn('student_id', $this->studentsQuery()->select('id'));
    }

    /**
     * Courses with at least one registration here, core first, then electives, then carry-overs.
     * One class can hold students of different curricula; each course is one column. When two
     * curricula have different courses with the same code, the code is labelled with its curriculum
     * (e.g. "EDU 211 (2024)") so screens, prints and Excel templates stay unambiguous.
     */
    public function courses()
    {
        $ids = (clone $this->registrationsQuery())->select('course_id')->distinct()->pluck('course_id');
        $courses = Course::with('curriculum:id,name')->whereIn('id', $ids)->get();

        foreach ($courses->groupBy('code')->filter(fn ($g) => $g->count() > 1) as $same) {
            $labels = $same->mapWithKeys(fn ($c) => [$c->id => static::curriculumTag($c->curriculum?->name)]);
            if ($labels->unique()->count() < $labels->count()) {
                $labels = $same->mapWithKeys(fn ($c) => [$c->id => $c->curriculum?->name ?? 'curriculum '.$c->curriculum_id]);
            }
            foreach ($same as $c) {
                // In memory only: synced as original, so it is never written back.
                $c->setRawAttributes(array_merge($c->getAttributes(), ['code' => $c->code.' ('.$labels[$c->id].')']), true);
            }
        }

        return $courses
            ->sortBy(fn ($c) => [$c->level != $this->level ? 2 : ($c->type === 'core' ? 0 : 1), $c->code])
            ->values();
    }

    /** "DPE 2024 Curriculum" → "2024"; otherwise the whole name. */
    public static function curriculumTag(?string $name): string
    {
        return $name && preg_match('/\b(\d{4}(?:\/\d{4})?)\b/', $name, $m) ? $m[1] : ($name ?? '?');
    }

    public function title(): string
    {
        return $this->session->name.' Session, '.($this->semester == 1 ? 'First' : 'Second').' Semester Result';
    }

    public function levelLabel(): string
    {
        return 'Diploma '.$this->level;
    }

    public function fileStem(string $suffix = ''): string
    {
        return strtoupper($this->school->code).'_'.$this->programme->code.'_D'.$this->level.'_'.str_replace('/', '-', $this->session->name).'_S'.$this->semester.($suffix ? '_'.$suffix : '');
    }
}

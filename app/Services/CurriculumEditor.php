<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Curriculum;
use App\Models\CurriculumIntake;
use App\Models\Enrollment;
use App\Models\Programme;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

/**
 * Changes to a curriculum's courses and to intake mapping. The curriculum screens and the Excel
 * imports both use these methods, so the same rules apply: students' registrations are protected,
 * credit-unit changes recalculate results, and only active curricula can be mapped to intakes.
 */
class CurriculumEditor
{
    /** Course fields that cannot change once students are registered for the course. */
    public const LOCKED_WHEN_USED = ['code', 'level', 'semester', 'type'];

    public static function normaliseCode(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', ' ', trim($code)));
    }

    public static function courseRules(Curriculum $curriculum, ?Course $course = null): array
    {
        return [
            'code' => ['required', 'string', 'max:12', function ($attr, $value, $fail) use ($curriculum, $course) {
                $q = Course::where(['curriculum_id' => $curriculum->id, 'code' => static::normaliseCode((string) $value)]);
                if ($course) {
                    $q->where('id', '!=', $course->id);
                }
                if ($q->exists()) {
                    $fail('This course code is already in '.$curriculum->name.'.');
                }
            }],
            'title' => 'required|string|max:200',
            'credit_units' => 'required|integer|min:1|max:12',
            'level' => 'required|in:1,2',
            'semester' => 'required|in:1,2',
            'type' => 'required|in:core,elective',
            'register_existing' => 'boolean',
        ];
    }

    /** @return array{0: Course, 1: int} the course and how many existing students were registered for it */
    public static function addCourse(Curriculum $curriculum, array $data, bool $registerExisting = false): array
    {
        unset($data['register_existing']);
        $data['code'] = static::normaliseCode($data['code']);
        $added = 0;
        $c = DB::transaction(function () use ($curriculum, $data, $registerExisting, &$added) {
            $c = $curriculum->courses()->create($data + ['programme_id' => $curriculum->programme_id]);
            if ($registerExisting && $c->type === 'core' && $curriculum->status === 'active') {
                $added = static::registerForExistingStudents($curriculum, $c);
            }

            return $c;
        });

        return [$c, $added];
    }

    /**
     * Register a new core course for students of this curriculum who are already enrolled at its level,
     * in the session where they took that level.
     */
    public static function registerForExistingStudents(Curriculum $curriculum, Course $course): int
    {
        $students = Student::where('curriculum_id', $curriculum->id)->whereIn('status', ['active', 'spillover'])->pluck('id');
        $enrolls = Enrollment::whereIn('student_id', $students)->where('level', $course->level)
            ->join('academic_sessions', 'academic_sessions.id', '=', 'enrollments.academic_session_id')
            ->orderBy('academic_sessions.start_year')->get(['enrollments.student_id', 'enrollments.academic_session_id'])
            ->unique('student_id');
        $n = 0;
        foreach ($enrolls as $e) {
            $reg = CourseRegistration::firstOrCreate(
                ['student_id' => $e->student_id, 'course_id' => $course->id, 'academic_session_id' => $e->academic_session_id],
                ['semester' => $course->semester, 'is_carry_over' => false]
            );
            $n += $reg->wasRecentlyCreated ? 1 : 0;
        }
        if ($n) {
            ResultCalculator::recomputeStudents($enrolls->pluck('student_id'));
        }

        return $n;
    }

    /** Why this change to a course is not allowed, or null. Students' registrations protect code, level, semester and type. */
    public static function updateBlocked(Course $course, array $data): ?array
    {
        if (! $course->registrations()->exists()) {
            return null;
        }
        foreach (static::LOCKED_WHEN_USED as $k) {
            $new = $k === 'code' ? static::normaliseCode((string) $data[$k]) : (string) $data[$k];
            if ($new !== (string) $course->{$k}) {
                return [$k, 'Students are registered for this course, so only its title and credit units can change.'];
            }
        }

        return null;
    }

    /** Save a course. Returns how many students' GPA and CGPA were recalculated (credit units changed). */
    public static function updateCourse(Course $course, array $data): int
    {
        unset($data['register_existing']);
        $data['code'] = static::normaliseCode($data['code']);
        $oldUnits = (int) $course->credit_units;
        $course->update($data);
        if ($oldUnits === (int) $data['credit_units']) {
            return 0;
        }
        $ids = CourseRegistration::where('course_id', $course->id)->distinct()->pluck('student_id');
        ResultCalculator::recomputeStudents($ids);

        return $ids->count();
    }

    public static function removeBlocked(Course $course, Curriculum $curriculum): ?string
    {
        return $course->registrations()->exists()
            ? 'Students are registered for '.$course->code.', so it cannot be removed from '.$curriculum->name.'.'
            : null;
    }

    /**
     * Map an intake to a curriculum (or unmap it with null).
     *
     * @return array{error: ?array, message: string, before: ?array, after: array}
     */
    public static function mapIntake(Programme $programme, AcademicSession $session, ?Curriculum $cur): array
    {
        $existing = CurriculumIntake::where(['programme_id' => $programme->id, 'entry_session_id' => $session->id])->first();
        $before = $existing ? ['curriculum_id' => $existing->curriculum_id] : null;
        if (! $cur) {
            $existing?->delete();

            return ['error' => null, 'before' => $before, 'after' => ['entry_session' => $session->name], 'action' => 'intake.unmapped',
                'message' => 'The '.$session->name.' intake of '.$programme->code.' has no curriculum now. Students already registered keep theirs.'];
        }
        if ($error = static::mapBlocked($programme, $cur, $existing?->curriculum_id)) {
            return ['error' => ['curriculum_id', $error], 'before' => $before, 'after' => [], 'action' => null, 'message' => $error];
        }
        CurriculumIntake::updateOrCreate(['programme_id' => $programme->id, 'entry_session_id' => $session->id], ['curriculum_id' => $cur->id]);
        // Students of this intake who have no curriculum yet (older records) get it now; others keep theirs.
        $filled = Student::where(['programme_id' => $programme->id, 'entry_session_id' => $session->id])->whereNull('curriculum_id')->update(['curriculum_id' => $cur->id]);
        $others = Student::where(['programme_id' => $programme->id, 'entry_session_id' => $session->id])->where('curriculum_id', '!=', $cur->id)->count();
        $msg = 'The '.$session->name.' intake of '.$programme->code.' follows '.$cur->name.'.';
        if ($others) {
            $msg .= ' '.$others.' students of this intake keep their current curriculum; change individual students on their page.';
        }

        return ['error' => null, 'before' => $before, 'action' => 'intake.mapped', 'message' => $msg,
            'after' => ['entry_session' => $session->name, 'curriculum_id' => $cur->id, 'curriculum' => $cur->name, 'students_filled' => $filled]];
    }

    public static function mapBlocked(Programme $programme, Curriculum $cur, ?int $currentCurriculumId): ?string
    {
        if ((int) $cur->programme_id !== (int) $programme->id) {
            return 'This curriculum belongs to another programme.';
        }
        if ($cur->status !== 'active' && (int) $currentCurriculumId !== (int) $cur->id) {
            return 'Only an active curriculum can be mapped to an intake.';
        }

        return null;
    }
}

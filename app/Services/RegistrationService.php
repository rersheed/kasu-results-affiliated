<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Exceptions\NoCurriculumException;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\CourseRegistration;
use App\Models\Enrollment;
use App\Models\Programme;
use App\Models\School;
use App\Models\Setting;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

class RegistrationService
{
    public static function nextRegNo(School $school, AcademicSession $entry, $programme = null): string
    {
        $format = Setting::get('reg_no_format') ?: 'KASU/IOE/{SCHOOL}/{YEAR}/{SEQ}';
        $count = Student::where('school_id', $school->id)->where('entry_session_id', $entry->id)->count();
        do {
            $count++;
            $reg = strtr($format, [
                '{SCHOOL}' => strtoupper($school->code),
                '{YEAR}' => (string) $entry->start_year,
                '{PROG}' => strtoupper($programme?->code ?? ''),
                '{SEQ}' => str_pad((string) $count, 4, '0', STR_PAD_LEFT),
            ]);
        } while (Student::where('reg_no', $reg)->exists());

        return $reg;
    }

    /** Is there already a student with the same name and date of birth, in any school? */
    public static function findDuplicate(string $surname, string $otherNames, ?string $dob, ?int $ignoreId = null): ?Student
    {
        $q = Student::whereRaw('lower(surname) = ?', [mb_strtolower(trim($surname))])
            ->whereRaw('lower(other_names) = ?', [mb_strtolower(trim($otherNames))]);
        if ($dob) {
            $q->whereDate('dob', $dob);
        }
        if ($ignoreId) {
            $q->where('id', '!=', $ignoreId);
        }

        return $dob ? $q->with('school')->first() : null;
    }

    /**
     * Create a student and enrol them from their entry session up to the current session,
     * so a school onboarded mid-way can upload its backlog.
     */
    public static function createStudent(array $data, School $school, AcademicSession $entry): Student
    {
        return DB::transaction(function () use ($data, $school, $entry) {
            $programme = Programme::findOrFail($data['programme_id']);
            $curriculum = Curriculum::forIntake($programme->id, $entry->id);
            if (! $curriculum) {
                throw NoCurriculumException::for($programme, $entry);
            }
            // The matric number: issued from the counter, or a typed-in existing number (checked and kept).
            MatricNumbers::assertCodes($programme, $school);
            $typed = strtoupper(trim((string) ($data['matric_no'] ?? '')));
            if ($typed !== '') {
                if ($err = MatricNumbers::check($typed, $programme, $school, $entry)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['matric_no' => $err]);
                }
                $matric = MatricNumbers::reserve($typed, $programme, $school, $entry);
            } else {
                $matric = MatricNumbers::next($programme, $school, $entry);
            }
            $student = Student::create(array_merge($data, [
                'school_id' => $school->id,
                'entry_session_id' => $entry->id,
                'curriculum_id' => $curriculum->id,
                'matric_no' => $matric,
                // New students use the matric number as their registration number too.
                'reg_no' => $data['reg_no'] ?? $matric,
                'current_level' => 1,
            ]));
            $current = AcademicSession::current();
            static::enroll($student, $entry, 1);
            $next = $entry->next();
            if ($next && $current && $next->start_year <= $current->start_year) {
                static::enroll($student, $next, 2);
            }

            return $student;
        });
    }

    /** The student's curriculum; one missing on an older record is filled from their intake. */
    public static function curriculumFor(Student $student): Curriculum
    {
        if ($student->curriculum_id && ($c = Curriculum::find($student->curriculum_id))) {
            return $c;
        }
        $c = Curriculum::forIntake($student->programme_id, $student->entry_session_id);
        if (! $c) {
            throw NoCurriculumException::for($student->programme ?? Programme::find($student->programme_id), $student->entrySession ?? AcademicSession::find($student->entry_session_id));
        }
        $student->update(['curriculum_id' => $c->id]);

        return $c;
    }

    /**
     * Register a student for a session: the core courses of their curriculum for the level,
     * plus any outstanding carry-overs (which stay on the original course).
     */
    public static function enroll(Student $student, AcademicSession $session, int $level): Enrollment
    {
        $curriculum = static::curriculumFor($student);

        return DB::transaction(function () use ($student, $session, $level, $curriculum) {
            $enrollment = Enrollment::firstOrCreate(
                ['student_id' => $student->id, 'academic_session_id' => $session->id],
                ['level' => $level]
            );
            if ($student->current_level < $level) {
                $student->update(['current_level' => $level]);
            }
            $alreadyHasLevelCourses = CourseRegistration::where('student_id', $student->id)
                ->whereHas('course', fn ($q) => $q->where('level', $level))
                ->where('is_carry_over', false)->exists();

            if (! $alreadyHasLevelCourses) {
                $cores = Course::where('curriculum_id', $curriculum->id)->where('level', $level)->where('type', 'core')->get();
                foreach ($cores as $c) {
                    CourseRegistration::firstOrCreate(
                        ['student_id' => $student->id, 'course_id' => $c->id, 'academic_session_id' => $session->id],
                        ['semester' => $c->semester, 'is_carry_over' => false]
                    );
                }
            }
            static::addCarryOvers($student, $session);

            return $enrollment;
        });
    }

    /** Courses whose latest attempt before this session was failed are carried over to the same semester. */
    public static function addCarryOvers(Student $student, AcademicSession $session): array
    {
        $added = [];
        foreach (ResultCalculator::outstandingCourses($student, $session->start_year * 10) as $courseId) {
            $course = Course::find($courseId);
            $reg = CourseRegistration::firstOrCreate(
                ['student_id' => $student->id, 'course_id' => $courseId, 'academic_session_id' => $session->id],
                ['semester' => $course->semester, 'is_carry_over' => true]
            );
            $added[] = $reg->id;
        }

        return $added;
    }

    /** Students of a school who could be registered for a session: promotions and spillovers. */
    public static function candidates(School $school, AcademicSession $session): array
    {
        $prev = $session->previous();
        if (! $prev) {
            return ['promote' => collect(), 'spillover' => collect()];
        }
        $enrolledNow = Enrollment::where('academic_session_id', $session->id)->pluck('student_id');
        $prevEnrolls = Enrollment::where('academic_session_id', $prev->id)
            ->whereHas('student', fn ($q) => $q->where('school_id', $school->id))
            ->whereNotIn('student_id', $enrolledNow)->with('student.programme')->get();

        $promote = $prevEnrolls->where('level', 1)->filter(fn ($e) => in_array($e->student->status, ['active']))->values();
        $spill = $prevEnrolls->where('level', 2)->filter(fn ($e) => in_array($e->student->status, ['active', 'spillover'])
            && count(ResultCalculator::outstandingCourses($e->student, $session->start_year * 10)) > 0)->values();

        return [
            'promote' => $promote->map(fn ($e) => $e->student)->values(),
            'spillover' => $spill->map(fn ($e) => $e->student)->values(),
        ];
    }

    /**
     * Save elective choices for students of one class. Electives offered to a student are those of
     * their own curriculum; an elective that already has scores is kept. Returns the students outside
     * their curriculum's elective-unit limits (a warning, not a block) and the courses kept.
     *
     * @param  array<int, array{student_id:int, course_ids?:array}>  $selections
     * @return array{warnings: int[], blocked: int[], rule_text: ?string, changed: int}
     */
    public static function saveElectives(\App\Support\Scope $scope, array $selections): array
    {
        $allowed = $scope->studentsQuery()->pluck('curriculum_id', 'id');
        $curricula = Curriculum::with('electiveRules')->whereIn('id', $allowed->filter()->unique())->get()->keyBy('id');
        $offered = Course::whereIn('curriculum_id', $curricula->keys())->where('level', $scope->level)->where('semester', $scope->semester)
            ->where('type', 'elective')->get()->groupBy('curriculum_id')->map(fn ($g) => $g->keyBy('id'));
        $out = ['warnings' => [], 'blocked' => [], 'rule_text' => null, 'changed' => 0];
        DB::transaction(function () use ($selections, $offered, $curricula, $scope, $allowed, &$out) {
            foreach ($selections as $sel) {
                if (! $allowed->has($sel['student_id'])) {
                    continue;
                }
                $cid = $allowed[$sel['student_id']];
                $electives = $offered[$cid] ?? collect();
                $rule = $cid ? $curricula[$cid]?->ruleFor($scope->level, $scope->semester) : null;
                $want = collect($sel['course_ids'] ?? [])->map(fn ($x) => (int) $x)->filter(fn ($id) => isset($electives[$id]));
                $have = CourseRegistration::where('student_id', $sel['student_id'])->where('academic_session_id', $scope->session->id)
                    ->whereIn('course_id', $electives->keys())->with('score')->get();
                $kept = collect();
                foreach ($have as $r) {
                    if (! $want->contains($r->course_id)) {
                        if ($r->score) {
                            $out['blocked'][] = $r->course_id;
                            $kept->push($r->course_id);

                            continue;
                        }
                        $r->delete();
                        $out['changed']++;
                    }
                }
                foreach ($want as $courseId) {
                    $reg = CourseRegistration::firstOrCreate(['student_id' => $sel['student_id'], 'course_id' => $courseId, 'academic_session_id' => $scope->session->id], ['semester' => $scope->semester]);
                    $out['changed'] += $reg->wasRecentlyCreated ? 1 : 0;
                }
                $units = $want->merge($kept)->unique()->sum(fn ($id) => $electives[$id]->credit_units);
                if ($rule && ($units < $rule->min_units || ($rule->max_units && $units > $rule->max_units))) {
                    $out['warnings'][] = $sel['student_id'];
                    $out['rule_text'] = $rule->min_units.'–'.($rule->max_units ?? 'any');
                }
            }
        });

        return $out;
    }
}

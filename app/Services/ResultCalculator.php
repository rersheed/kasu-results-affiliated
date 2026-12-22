<?php

namespace App\Services;

use App\Models\ClassBand;
use App\Models\CourseRegistration;
use App\Models\Enrollment;
use App\Models\SemesterResult;
use App\Models\Setting;
use App\Models\Student;
use Illuminate\Support\Collection;

/**
 * GPA = sum(credit units x grade point) / sum(credit units), for one semester.
 * CGPA = the same over every semester so far. Retakes count per the carry_over_rule setting:
 * "both" keeps every attempt, "replace" keeps only the latest attempt of each course.
 */
class ResultCalculator
{
    /** Grade point a registration contributes, or null when it does not count yet (no score, or INC-type code). */
    public static function pointOf(CourseRegistration $reg): ?float
    {
        $s = $reg->score;
        if (! $s) {
            return null;
        }
        if ($s->special_code) {
            $code = Grading::codes()[$s->special_code] ?? null;

            return ($code && $code['counts_as'] === 'exclude') ? null : 0.0;
        }
        if ($s->total === null) {
            return null;
        }

        return (float) $s->grade_point;
    }

    protected static function keyOf(CourseRegistration $reg): int
    {
        return $reg->session->start_year * 10 + $reg->semester;
    }

    protected static function loadRegs(Student $student): Collection
    {
        return CourseRegistration::with(['course', 'score', 'session'])->where('student_id', $student->id)->get();
    }

    /** Course ids whose latest counted attempt strictly before $beforeKey (start_year*10+semester) is a fail. */
    public static function outstandingCourses(Student $student, int $beforeKey, ?Collection $regs = null): array
    {
        $regs ??= static::loadRegs($student);
        $latest = [];
        foreach ($regs as $r) {
            $k = static::keyOf($r);
            if ($k >= $beforeKey) {
                continue;
            }
            $p = static::pointOf($r);
            if ($p === null) {
                continue;
            }
            if (! isset($latest[$r->course_id]) || $latest[$r->course_id]['k'] < $k) {
                $latest[$r->course_id] = ['k' => $k, 'p' => $p];
            }
        }

        return array_keys(array_filter($latest, fn ($x) => $x['p'] <= 0));
    }

    /** Recalculate and store every semester result for a student. */
    public static function recomputeStudent(Student $student): void
    {
        $regs = static::loadRegs($student);
        $rule = Setting::get('carry_over_rule', 'both');
        $probation = Setting::get('probation_cgpa');
        $levels = Enrollment::where('student_id', $student->id)->pluck('level', 'academic_session_id');

        $groups = $regs->groupBy(fn ($r) => static::keyOf($r))->sortKeys();
        $keep = [];
        foreach ($groups as $key => $semRegs) {
            $sessionId = $semRegs->first()->academic_session_id;
            $semester = $key % 10;
            $tcr = 0; $tce = 0; $twp = 0.0;
            foreach ($semRegs as $r) {
                $p = static::pointOf($r);
                if ($p === null) {
                    continue;
                }
                $cu = (int) $r->course->credit_units;
                $tcr += $cu;
                $twp += $cu * $p;
                if ($p > 0) {
                    $tce += $cu;
                }
            }

            // Cumulative up to and including this semester.
            $upto = $regs->filter(fn ($r) => static::keyOf($r) <= $key && static::pointOf($r) !== null);
            if ($rule === 'replace') {
                $upto = $upto->sortBy(fn ($r) => static::keyOf($r))->groupBy('course_id')->map(fn ($g) => $g->last())->values();
            }
            $ctcr = 0; $ctce = 0; $ctwp = 0.0;
            foreach ($upto as $r) {
                $cu = (int) $r->course->credit_units;
                $p = static::pointOf($r);
                $ctcr += $cu;
                $ctwp += $cu * $p;
                if ($p > 0) {
                    $ctce += $cu;
                }
            }
            $gpa = $tcr ? round($twp / $tcr, 2) : 0;
            $cgpa = $ctcr ? round($ctwp / $ctcr, 2) : 0;

            $outIds = static::outstandingCourses($student, $key + 1, $regs);
            $outCodes = $regs->whereIn('course_id', $outIds)->pluck('course.code')->unique()->sort()->values()->all();
            // Remark: "Pass", or the courses still owed (no label needed), plus any other issue.
            $codeOf = fn ($r) => $r->course->code;
            $noScore = $semRegs->filter(fn ($r) => ! $r->score)->map($codeOf)->sort()->values();
            $excluded = $semRegs->filter(fn ($r) => $r->score && $r->score->special_code && static::pointOf($r) === null)
                ->map(fn ($r) => $r->score->special_code.': '.$r->course->code)->sort()->values();
            $parts = [];
            if ($probation !== null && $probation !== '' && $ctcr && $cgpa < (float) $probation) {
                $parts[] = 'Probation';
            }
            if ($outCodes) {
                $parts[] = implode(', ', $outCodes);
            }
            foreach ($excluded as $x) {
                $parts[] = $x;
            }
            if ($noScore->count() === $semRegs->count()) {
                $parts = ['Awaiting results'];
            } elseif ($noScore->isNotEmpty()) {
                $parts[] = 'No score: '.$noScore->implode(', ');
            }
            $remark = $parts ? implode('; ', $parts) : 'Pass';

            $res = SemesterResult::updateOrCreate(
                ['student_id' => $student->id, 'academic_session_id' => $sessionId, 'semester' => $semester],
                [
                    'level' => $levels[$sessionId] ?? $semRegs->first()->course->level,
                    'tcr' => $tcr, 'tce' => $tce, 'twp' => $twp, 'gpa' => $gpa,
                    'ctcr' => $ctcr, 'ctce' => $ctce, 'ctwp' => $ctwp, 'cgpa' => $cgpa,
                    'remark' => $remark, 'outstanding' => $outCodes,
                ]
            );
            $keep[] = $res->id;
        }
        SemesterResult::where('student_id', $student->id)->whereNotIn('id', $keep)->delete();
    }

    public static function recomputeStudents(iterable $studentIds): int
    {
        Grading::flush();
        $n = 0;
        foreach (Student::whereIn('id', collect($studentIds)->unique()->all())->get() as $s) {
            static::recomputeStudent($s);
            $n++;
        }

        return $n;
    }

    /** After a Diploma 2 result is approved: graduate students with no carry-overs, others become spillover. */
    public static function evaluateGraduation(Student $student): void
    {
        $regs = static::loadRegs($student);
        $hasSem4 = $regs->contains(fn ($r) => $r->course->level == 2 && $r->course->semester == 2 && static::pointOf($r) !== null);
        if (! $hasSem4) {
            return;
        }
        $out = static::outstandingCourses($student, PHP_INT_MAX, $regs);
        $last = SemesterResult::where('student_id', $student->id)->get()
            ->sortBy(fn ($r) => (\App\Models\AcademicSession::find($r->academic_session_id)->start_year * 10) + $r->semester)->last();
        if (empty($out) && $last) {
            $student->update([
                'status' => 'graduated',
                'final_cgpa' => $last->cgpa,
                'final_class' => ClassBand::labelFor((float) $last->cgpa),
            ]);
        } else {
            $student->update(['status' => 'spillover']);
        }
    }
}

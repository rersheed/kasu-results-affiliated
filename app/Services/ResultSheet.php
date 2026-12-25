<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Enrollment;
use App\Models\Programme;
use App\Models\School;
use App\Models\SemesterResult;
use App\Models\Setting;
use App\Models\Signatory;
use App\Models\Student;
use App\Support\Media;
use App\Support\Scope;

/** Builds the data behind every result view, used by the screen, the PDF and the Excel download. */
class ResultSheet
{
    public static function header(School $school, Programme $programme, string $line, ?string $levelLabel = null): array
    {
        $logo = Setting::get('logo_path');

        return [
            'logo_path' => $logo ? storage_path('app/public/'.$logo) : public_path('images/kasu-logo.png'),
            'logo_url' => $logo ? Media::url($logo) : asset('images/kasu-logo.png'),
            // A custom logo is faded with CSS opacity; the bundled KASU logo has a pre-faded copy.
            'watermark_path' => $logo ? storage_path('app/public/'.$logo) : public_path('images/kasu-logo-watermark.png'),
            'watermark_url' => $logo ? Media::url($logo) : asset('images/kasu-logo-watermark.png'),
            'watermark_faded' => ! $logo,
            'university' => Setting::get('university_name'),
            'college' => Setting::get('college_name'),
            'institute' => Setting::get('institute_name'),
            'school' => $school->name,
            'programme' => $programme->name.($levelLabel ? ' ('.$levelLabel.')' : ''),
            'title' => $line,
        ];
    }

    public static function signatories(int $sessionId): array
    {
        return Signatory::where('academic_session_id', $sessionId)->orderBy('sort')->get()
            ->map(fn ($s) => [
                'name' => $s->name, 'title' => $s->title, 'position' => $s->position,
                // The PDF reads the file from disk; the screen loads it through the media route.
                'signature_path' => Media::localPath($s->signature_path),
                'signature_url' => Media::exists($s->signature_path) ? Media::url($s->signature_path) : null,
            ])->all();
    }

    protected static function cell(?CourseRegistration $r): ?array
    {
        if (! $r) {
            return null;
        }
        $s = $r->score;

        return [
            'ca' => $s?->ca, 'exam' => $s?->exam, 'total' => $s?->total,
            'grade' => $s?->grade, 'code' => $s?->special_code, 'carry' => $r->is_carry_over,
        ];
    }

    protected static function resultRow(?SemesterResult $r): ?array
    {
        return $r ? $r->only(['tcr', 'tce', 'twp', 'gpa', 'ctcr', 'ctce', 'ctwp', 'cgpa', 'remark', 'outstanding']) : null;
    }

    public static function broadsheet(Scope $scope): array
    {
        $courses = $scope->courses();
        $regs = $scope->registrationsQuery()->with('score')->get()->groupBy('student_id');
        $students = $scope->studentsQuery()->get()->filter(fn ($s) => isset($regs[$s->id]))->values();
        $results = SemesterResult::where('academic_session_id', $scope->session->id)->where('semester', $scope->semester)
            ->whereIn('student_id', $students->pluck('id'))->get()->keyBy('student_id');

        $rows = $students->map(function ($st) use ($courses, $regs, $results) {
            $mine = $regs[$st->id]->keyBy('course_id');

            return [
                'student' => ['id' => $st->id, 'reg_no' => $st->number, 'name' => $st->full_name, 'sex' => $st->sex],
                'cells' => $courses->mapWithKeys(fn ($c) => [$c->id => static::cell($mine[$c->id] ?? null)])->all(),
                'result' => static::resultRow($results[$st->id] ?? null),
            ];
        });

        return [
            'courses' => $courses->map(fn ($c) => $c->only(['id', 'code', 'title', 'credit_units', 'type', 'level', 'semester']))->values()->all(),
            'rows' => $rows->values()->all(),
        ];
    }

    public static function summary(Scope $scope): array
    {
        $b = static::broadsheet($scope);
        $results = collect($b['rows'])->pluck('result')->filter();
        $withCarry = $results->filter(fn ($r) => ! empty($r['outstanding']))->count();
        $courseStats = collect($b['courses'])->map(function ($c) use ($b) {
            $cells = collect($b['rows'])->pluck('cells.'.$c['id'])->filter();
            $scored = $cells->filter(fn ($x) => $x['total'] !== null || $x['code']);
            $passed = $scored->filter(fn ($x) => ! $x['code'] && $x['grade'] && $x['grade'] !== 'F');
            $dist = $scored->countBy(fn ($x) => $x['code'] ?: $x['grade'])->all();

            return [
                'code' => $c['code'], 'title' => $c['title'], 'credit_units' => $c['credit_units'],
                'registered' => $cells->count(), 'scored' => $scored->count(), 'passed' => $passed->count(),
                'pass_rate' => $scored->count() ? round(100 * $passed->count() / $scored->count(), 1) : null,
                'distribution' => $dist,
            ];
        })->all();

        return [
            'students' => count($b['rows']),
            'with_results' => $results->count(),
            'passed_all' => $results->count() - $withCarry,
            'with_carry_overs' => $withCarry,
            'highest_gpa' => $results->max('gpa'),
            'lowest_gpa' => $results->min('gpa'),
            'average_gpa' => $results->count() ? round($results->avg('gpa'), 2) : null,
            'courses' => $courseStats,
        ];
    }

    public static function statement(Student $student, AcademicSession $session, int $semester): array
    {
        $regs = CourseRegistration::with(['course', 'score'])->where('student_id', $student->id)
            ->where('academic_session_id', $session->id)->where('semester', $semester)->get()
            ->sortBy(fn ($r) => [$r->is_carry_over ? 1 : 0, $r->course->code])->values();
        $res = SemesterResult::where('student_id', $student->id)->where('academic_session_id', $session->id)->where('semester', $semester)->first();
        $level = Enrollment::where('student_id', $student->id)->where('academic_session_id', $session->id)->value('level') ?? 1;

        return [
            'student' => array_merge($student->only(['id', 'full_name', 'sex', 'status']) + ['reg_no' => $student->number], ['level' => $level]),
            'level' => $level,
            'courses' => $regs->map(fn ($r) => [
                'registration_id' => $r->id,
                'code' => $r->course->code, 'title' => $r->course->title, 'credit_units' => $r->course->credit_units,
                'ca' => $r->score?->ca, 'exam' => $r->score?->exam, 'total' => $r->score?->total,
                'grade' => $r->score?->grade, 'grade_point' => $r->score?->grade_point, 'code_special' => $r->score?->special_code,
                'weighted' => ($r->score && $r->score->grade_point !== null) ? $r->score->grade_point * $r->course->credit_units : null,
                'carry' => $r->is_carry_over,
            ])->all(),
            'result' => static::resultRow($res),
        ];
    }

    /** Final results for the class that finished Diploma 2 in this session. */
    public static function final(School $school, Programme $programme, AcademicSession $session): array
    {
        $students = Student::where('school_id', $school->id)->where('programme_id', $programme->id)
            ->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $session->id)->where('level', 2))
            ->orderBy('surname')->get();
        $rows = $students->map(function ($st) {
            $last = SemesterResult::where('student_id', $st->id)->get()
                ->sortBy(fn ($r) => AcademicSession::find($r->academic_session_id)->start_year * 10 + $r->semester)->last();

            return [
                'student' => ['id' => $st->id, 'reg_no' => $st->number, 'name' => $st->full_name, 'sex' => $st->sex],
                'ctcr' => $last?->ctcr, 'ctce' => $last?->ctce, 'ctwp' => $last?->ctwp,
                'cgpa' => $last?->cgpa, 'class' => $st->final_class, 'status' => $st->status,
                'outstanding' => $last?->outstanding ?? [],
            ];
        });
        $byClass = $rows->where('status', 'graduated')->countBy('class')->all();

        return ['rows' => $rows->values()->all(), 'by_class' => $byClass, 'graduated' => $rows->where('status', 'graduated')->count(), 'spillover' => $rows->where('status', 'spillover')->count()];
    }

    public static function course(Scope $scope, Course $course): array
    {
        $regs = $scope->registrationsQuery()->where('course_id', $course->id)->with(['score', 'student'])->get()
            ->sortBy(fn ($r) => [$r->student->surname, $r->student->other_names])->values();
        $rows = $regs->map(fn ($r) => [
            'registration_id' => $r->id,
            'reg_no' => $r->student->number, 'name' => $r->student->full_name,
            'ca' => $r->score?->ca, 'exam' => $r->score?->exam, 'total' => $r->score?->total,
            'grade' => $r->score?->special_code ?: $r->score?->grade, 'carry' => $r->is_carry_over,
        ]);
        $scored = $rows->filter(fn ($r) => $r['grade']);

        return [
            'course' => $course->only(['id', 'code', 'title', 'credit_units']),
            'rows' => $rows->all(),
            'distribution' => $scored->countBy('grade')->all(),
            'average' => $scored->whereNotNull('total')->count() ? round($scored->whereNotNull('total')->avg('total'), 1) : null,
        ];
    }
}

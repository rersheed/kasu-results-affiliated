<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Setting;
use App\Models\Student;
use App\Models\UploadBatch;
use App\Services\ExcelService;
use App\Services\Grading;
use App\Services\ResultCalculator;
use App\Services\ScoreService;
use App\Services\SemesterPlanner;
use App\Support\Scope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ScoreController extends Controller
{
    /** Props every score-entry screen needs. */
    protected function base(Request $request, ?Scope $scope): array
    {
        $user = $request->user();
        $props = [
            'scope' => $scope?->params(),
            'filterOptions' => FilterOptions::for($user),
            'mode' => ScoreService::mode(),
            'caMax' => (float) Setting::get('ca_max'),
            'examMax' => (float) Setting::get('exam_max'),
            'codes' => collect(Grading::codes())->map(fn ($v, $k) => ['code' => $k] + $v)->values(),
        ];
        if ($scope) {
            $batch = $scope->batch();
            $props += [
                'scale' => Grading::scaleFor($scope->session->id),
                'batch' => $batch->only(['id', 'status', 'comment']),
                'blockReason' => SemesterPlanner::editBlockReason($user, $batch),
                'stageLabel' => SemesterPlanner::label($scope->level, $scope->semester),
                // "editable" is false for courses a school result officer is not assigned (shown read-only).
                'courses' => $scope->courses()->map(fn ($c) => $c->only(['id', 'code', 'title', 'credit_units', 'type', 'level']) + ['editable' => $this->canEnter($user, $scope, $c->id)])->values(),
                'officer' => $user->isSchoolOfficer(),
            ];
        }

        return $props;
    }

    protected function canEnter($user, Scope $scope, int $courseId): bool
    {
        return $user->canEnterCourse($scope->school->id, $courseId, $scope->session->id);
    }

    /** A school result officer may only open, upload or paste the courses assigned to them. */
    protected function assertCourse(Request $request, Scope $scope, int $courseId): void
    {
        abort_unless($this->canEnter($request->user(), $scope, $courseId), 403, 'This course is not assigned to you.');
    }

    protected function regRow(CourseRegistration $r, ?bool $locked = null): array
    {
        $s = $r->score;

        return [
            'registration_id' => $r->id, 'student_id' => $r->student_id,
            'reg_no' => $r->student->number, 'name' => $r->student->full_name,
            'course_id' => $r->course_id, 'course' => $r->course?->code, 'cu' => $r->course?->credit_units,
            'carry' => $r->is_carry_over,
            'ca' => $s?->ca, 'exam' => $s?->exam, 'total' => $s?->total, 'code' => $s?->special_code, 'grade' => $s?->grade,
            'locked' => (bool) $locked,
        ];
    }

    public function byCourse(Request $request)
    {
        $scope = Scope::fromRequest($request, false);
        $props = $this->base($request, $scope);
        if ($scope && ($cid = $request->integer('course_id'))) {
            $course = Course::findOrFail($cid);
            if ($request->user()->isSchoolOfficer()) {
                $this->assertCourse($request, $scope, $cid);
            }
            $props['course'] = $course->only(['id', 'code', 'title', 'credit_units']);
            $props['rows'] = $scope->registrationsQuery()->where('course_id', $cid)->with(['student', 'score', 'course'])->get()
                ->sortBy(fn ($r) => [$r->student->surname, $r->student->other_names])->values()->map(fn ($r) => $this->regRow($r));
            $props['courseBlocked'] = ! $this->canEnter($request->user(), $scope, $cid) ? 'This course is not assigned to you.' : null;
        }

        return Inertia::render('Scores/ByCourse', $props);
    }

    public function byStudent(Request $request)
    {
        $scope = Scope::fromRequest($request, false);
        $props = $this->base($request, $scope);
        if ($scope) {
            $students = $scope->studentsQuery()->whereHas('registrations', fn ($q) => $q->where('academic_session_id', $scope->session->id)->where('semester', $scope->semester))->get();
            $props['students'] = $students->map(fn ($s) => ['id' => $s->id, 'reg_no' => $s->number, 'full_name' => $s->full_name])->values();
            if ($sid = $request->integer('student_id')) {
                $props['student_id'] = $sid;
                $user = $request->user();
                $props['rows'] = $scope->registrationsQuery()->where('student_id', $sid)->with(['student', 'score', 'course'])->get()
                    ->sortBy(fn ($r) => [$r->is_carry_over, $r->course->code])->values()->map(fn ($r) => array_merge($this->regRow($r, ! $this->canEnter($user, $scope, $r->course_id)), ['title' => $r->course->title]));
                $props['result'] = \App\Models\SemesterResult::where(['student_id' => $sid, 'academic_session_id' => $scope->session->id, 'semester' => $scope->semester])->first();
            }
        }

        return Inertia::render('Scores/ByStudent', $props);
    }

    public function broadsheet(Request $request)
    {
        $scope = Scope::fromRequest($request, false);
        $props = $this->base($request, $scope);
        if ($scope) {
            $regs = $scope->registrationsQuery()->with(['student', 'score', 'course'])->get();
            $user = $request->user();
            $locked = $regs->pluck('course_id')->unique()->mapWithKeys(fn ($id) => [$id => ! $this->canEnter($user, $scope, $id)]);
            $props['rows'] = $regs->groupBy('student_id')->map(function ($g) use ($locked) {
                $st = $g->first()->student;

                return [
                    'student_id' => $st->id, 'reg_no' => $st->number, 'name' => $st->full_name, 'surname' => $st->surname,
                    'cells' => $g->mapWithKeys(fn ($r) => [$r->course_id => $this->regRow($r, $locked[$r->course_id])]),
                ];
            })->sortBy('name')->values();
            $props['results'] = \App\Models\SemesterResult::where('academic_session_id', $scope->session->id)->where('semester', $scope->semester)
                ->whereIn('student_id', $regs->pluck('student_id'))->get(['student_id', 'gpa', 'cgpa', 'remark'])->keyBy('student_id');
        }

        return Inertia::render('Scores/Broadsheet', $props);
    }

    /** Save many scores at once (grids, paste). Returns per-row errors and updated GPA/CGPA. */
    public function save(Request $request)
    {
        $data = $request->validate(['entries' => 'required|array|max:2000', 'entries.*.registration_id' => 'required|integer']);
        // validate() keeps only keys that have rules, so read the full rows from the input.
        $data['entries'] = $request->input('entries');
        $user = $request->user();
        $regs = CourseRegistration::with(['student', 'score', 'course'])->whereIn('id', collect($data['entries'])->pluck('registration_id'))->get()->keyBy('id');
        // A school result officer saving a course that is not assigned to them is refused outright.
        if ($user->isSchoolOfficer()) {
            foreach ($regs as $reg) {
                abort_unless($user->canEnterCourse($reg->student->school_id, $reg->course_id, $reg->academic_session_id), 403, 'This course is not assigned to you: '.$reg->course?->code.'.');
            }
        }
        $errors = []; $saved = 0; $students = [];
        $checked = [];
        DB::transaction(function () use ($data, $regs, $user, &$errors, &$saved, &$students, &$checked, $request) {
            foreach ($data['entries'] as $e) {
                $reg = $regs[$e['registration_id']] ?? null;
                if (! $reg) {
                    $errors[$e['registration_id']] = 'Not found';

                    continue;
                }
                $key = $reg->academic_session_id.'-'.$reg->semester.'-'.$reg->student->school_id.'-'.$reg->student->programme_id.'-'.$reg->course_id;
                try {
                    if (! isset($checked[$key])) {
                        ScoreService::assertEditable($user, $reg);
                        $checked[$key] = true;
                    }
                } catch (ValidationException $ex) {
                    $errors[$reg->id] = collect($ex->errors())->flatten()->first();

                    continue;
                }
                [$vals, $err] = ScoreService::normalise($e);
                if ($err) {
                    $errors[$reg->id] = $err;

                    continue;
                }
                ScoreService::save($reg, $vals, $user, $request->input('via', 'grid'));
                $saved++;
                $students[] = $reg->student_id;
            }
        });
        ResultCalculator::recomputeStudents($students);
        $fresh = CourseRegistration::with('score')->whereIn('id', $regs->keys())->get()
            ->mapWithKeys(fn ($r) => [$r->id => ['total' => $r->score?->total, 'grade' => $r->score?->grade, 'code' => $r->score?->special_code, 'ca' => $r->score?->ca, 'exam' => $r->score?->exam]]);
        $results = \App\Models\SemesterResult::whereIn('student_id', array_unique($students))->get(['student_id', 'academic_session_id', 'semester', 'gpa', 'cgpa', 'remark']);

        return response()->json(['saved' => $saved, 'errors' => $errors, 'scores' => $fresh, 'results' => $results]);
    }

    /** Paste from Excel: lines of "matric no <tab> score" (or matric no, CA, exam). Matches rows by matric number (or the old registration number). */
    public function paste(Request $request)
    {
        $scope = Scope::fromRequest($request);
        $data = $request->validate(['course_id' => 'required|exists:courses,id', 'text' => 'required|string|max:200000']);
        $this->assertCourse($request, $scope, (int) $data['course_id']);
        if ($reason = SemesterPlanner::editBlockReason($request->user(), $scope->batch())) {
            return response()->json(['message' => $reason], 422);
        }
        // Lines may start with the matric number or the old registration number.
        $regs = [];
        foreach ($scope->registrationsQuery()->where('course_id', $data['course_id'])->with('student')->get() as $r) {
            foreach (\App\Models\Student::numberKeys($r->student) as $k) {
                $regs[$k] = $r;
            }
        }
        $split = ScoreService::mode() === 'split';
        $entries = []; $errors = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($data['text'])) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = array_map('trim', preg_split('/\t|,|;/', $line));
            $reg = strtoupper($cols[0] ?? '');
            if (in_array(strtolower($reg), ['reg no', 'reg. no.', 'regno', 'registration number', 'matric no', 'matric number', 'matric no.'])) {
                continue;
            }
            if (! isset($regs[$reg])) {
                $errors[] = ['line' => $i + 1, 'text' => $line, 'message' => 'Matric number not found for this course'];

                continue;
            }
            $vals = array_values(array_filter(array_slice($cols, 1), fn ($v) => $v !== ''));
            $in = ['registration_id' => $regs[$reg]->id];
            if (isset($vals[0]) && preg_match('/^[A-Za-z]+$/', $vals[0])) {
                $in['code'] = $vals[0];
            } elseif ($split && count($vals) >= 2) {
                [$in['ca'], $in['exam']] = [$vals[0], $vals[1]];
            } else {
                if ($split && count($vals) === 1) {
                    $errors[] = ['line' => $i + 1, 'text' => $line, 'message' => 'Give both CA and exam, e.g. "REGNO<tab>25<tab>48"'];

                    continue;
                }
                $in['total'] = $vals[0] ?? null;
            }
            [$norm, $err] = ScoreService::normalise($in);
            if ($err) {
                $errors[] = ['line' => $i + 1, 'text' => $line, 'message' => $err];

                continue;
            }
            $entries[] = array_merge($in, ['reg_no' => $regs[$reg]->student->number, 'name' => $regs[$reg]->student->full_name, 'preview' => $norm]);
        }

        return response()->json(['entries' => $entries, 'errors' => $errors]);
    }

    public function upload(Request $request)
    {
        $scope = Scope::fromRequest($request, false);
        $props = $this->base($request, $scope);
        $props['type'] = $request->string('type', 'course')->toString();
        $props['course_id'] = $request->integer('course_id') ?: null;

        return Inertia::render('Scores/Upload', $props);
    }

    public function template(Request $request, string $type)
    {
        $scope = Scope::fromRequest($request);
        if ($type === 'course') {
            $course = Course::findOrFail($request->integer('course_id'));
            $this->assertCourse($request, $scope, $course->id);

            return ExcelService::download(ExcelService::courseTemplate($scope, $course), $scope->fileStem(str_replace(' ', '', $course->code)).'.xlsx');
        }

        return ExcelService::download(ExcelService::semesterTemplate($scope, $request->user()), $scope->fileStem('SEMESTER').'.xlsx');
    }

    public function uploadPreview(Request $request, string $type)
    {
        $scope = Scope::fromRequest($request);
        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv|max:10240']);
        if ($reason = SemesterPlanner::editBlockReason($request->user(), $scope->batch())) {
            return response()->json(['message' => $reason], 422);
        }
        $path = $request->file('file')->store('uploads');
        $full = storage_path('app/private/'.$path);
        if ($type === 'course') {
            $course = Course::findOrFail($request->integer('course_id'));
            $this->assertCourse($request, $scope, $course->id);
            $res = ExcelService::parseCourseScores($full, $scope, $course);
        } else {
            $res = ExcelService::parseSemesterScores($full, $scope, $request->user());
        }
        $batch = UploadBatch::create([
            'user_id' => $request->user()->id, 'school_id' => $scope->school->id, 'type' => 'scores_'.$type,
            'original_name' => $request->file('file')->getClientOriginalName(), 'file_path' => $path,
            'rows_ok' => $res['counts']['new'], 'rows_changed' => $res['counts']['changed'], 'rows_failed' => count($res['errors']),
            'errors' => $res['errors'], 'payload' => $res['rows'], 'context' => $scope->params() + ['course_id' => $request->integer('course_id') ?: null],
        ]);

        return response()->json(['batch_id' => $batch->id] + $res);
    }

    public function uploadCommit(Request $request, UploadBatch $batch)
    {
        abort_unless(str_starts_with($batch->type, 'scores_') && $batch->status === 'preview' && $batch->user_id === $request->user()->id, 422, 'This upload has already been saved or discarded.');
        $user = $request->user();
        $regs = CourseRegistration::with(['student', 'score', 'course'])->whereIn('id', collect($batch->payload)->pluck('registration_id'))->get()->keyBy('id');
        $saved = 0; $students = []; $errors = [];
        DB::transaction(function () use ($batch, $regs, $user, &$saved, &$students, &$errors) {
            foreach ($batch->payload as $row) {
                $reg = $regs[$row['registration_id']] ?? null;
                if (! $reg) {
                    continue;
                }
                try {
                    ScoreService::assertEditable($user, $reg);
                } catch (ValidationException $e) {
                    $errors[] = $row['reg_no'].' '.$row['course'].': '.collect($e->errors())->flatten()->first();

                    continue;
                }
                ScoreService::save($reg, $row['new'], $user, 'excel:'.$batch->id);
                $saved++;
                $students[] = $reg->student_id;
            }
            $batch->update(['status' => 'committed']);
        });
        ResultCalculator::recomputeStudents($students);
        AuditLog::record('scores.uploaded', 'upload_batch', $batch->id, null, ['saved' => $saved]);

        return response()->json(['saved' => $saved, 'errors' => $errors, 'message' => $saved.' scores saved.']);
    }

    public function discard(Request $request, UploadBatch $batch)
    {
        abort_unless($batch->user_id === $request->user()->id && $batch->status === 'preview', 422);
        $batch->update(['status' => 'discarded']);

        return response()->json(['ok' => true]);
    }
}

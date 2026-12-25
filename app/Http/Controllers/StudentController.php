<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Exceptions\NoCurriculumException;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Curriculum;
use App\Models\Enrollment;
use App\Models\Programme;
use App\Models\School;
use App\Models\SemesterResult;
use App\Models\Student;
use App\Models\UploadBatch;
use App\Services\ExcelService;
use App\Services\MatricNumbers;
use App\Services\RegistrationService;
use App\Services\ResultCalculator;
use App\Services\SemesterPlanner;
use App\Support\Scope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class StudentController extends Controller
{
    protected function schoolFor(Request $request, bool $required = true): ?School
    {
        $user = $request->user();
        $id = $user->isSchool() ? $user->school_id : $request->integer('school_id');
        if (! $id) {
            abort_if($required, 422, 'Choose a college.');

            return null;
        }
        abort_unless($user->canAccessSchool($id), 403);

        return School::findOrFail($id);
    }

    protected function assertManager(Request $request): void
    {
        abort_unless($request->user()->isSchoolAdmin() || $request->user()->isKasuAdmin(), 403, 'Only college admins and KASU admins can manage students.');
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $school = $this->schoolFor($request, false);
        $session = $request->integer('session_id') ? AcademicSession::find($request->integer('session_id')) : AcademicSession::current();
        $q = Student::with(['programme:id,code,name', 'school:id,code,name', 'entrySession:id,name'])->orderBy('surname')->orderBy('other_names');
        if ($school) {
            $q->where('school_id', $school->id);
        } elseif ($user->role === 'kasu_officer' && $user->assignments->whereNotNull('school_id')->isNotEmpty()) {
            $q->whereIn('school_id', $user->assignments->pluck('school_id')->filter());
        }
        if ($p = $request->integer('programme_id')) {
            $q->where('programme_id', $p);
        }
        if ($session && $request->filled('level')) {
            $q->whereHas('enrollments', fn ($w) => $w->where('academic_session_id', $session->id)->where('level', $request->integer('level')));
        } elseif ($session && $request->boolean('in_session', true)) {
            $q->whereHas('enrollments', fn ($w) => $w->where('academic_session_id', $session->id));
        }
        if ($st = $request->string('status')->toString()) {
            $q->where('status', $st);
        }
        if ($s = $request->string('search')->toString()) {
            $q->where(fn ($w) => $w->where('reg_no', 'like', "%$s%")->orWhere('matric_no', 'like', "%$s%")->orWhere('surname', 'like', "%$s%")->orWhere('other_names', 'like', "%$s%"));
        }
        $students = $q->paginate(50)->withQueryString();
        $levels = Enrollment::whereIn('student_id', collect($students->items())->pluck('id'))->where('academic_session_id', $session?->id)->pluck('level', 'student_id');
        $carry = CourseRegistration::whereIn('student_id', collect($students->items())->pluck('id'))->where('academic_session_id', $session?->id)->where('is_carry_over', true)
            ->selectRaw('student_id, count(*) as n')->groupBy('student_id')->pluck('n', 'student_id');
        $students->getCollection()->transform(fn ($s) => array_merge($s->toArray(), ['session_level' => $levels[$s->id] ?? null, 'carry_overs' => $carry[$s->id] ?? 0]));

        return Inertia::render('Students/Index', [
            'students' => $students,
            'filters' => array_merge($request->only(['school_id', 'programme_id', 'level', 'status', 'search']), ['session_id' => $session?->id]),
            'schools' => $user->isKasu() ? School::orderBy('name')->get(['id', 'name', 'code']) : [],
            'programmes' => $school ? $school->programmes()->get(['programmes.id', 'name', 'code']) : Programme::orderBy('name')->get(['id', 'name', 'code']),
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name', 'status']),
            'school' => $school?->only(['id', 'name', 'code']),
            'candidates' => ($school && $session) ? RegistrationService::candidates($school, $session) : null,
            'canManage' => $user->isSchoolAdmin() || $user->isKasuAdmin(),
        ]);
    }

    protected function personalRules(): array
    {
        return Student::personalRules();
    }

    public function store(Request $request)
    {
        $this->assertManager($request);
        $school = $this->schoolFor($request);
        $data = $request->validate($this->personalRules() + [
            'programme_id' => 'required|exists:programmes,id',
            'entry_session_id' => 'required|exists:academic_sessions,id',
        ]);
        abort_unless($school->programmes()->where('programmes.id', $data['programme_id'])->exists(), 422, 'This college does not run that programme.');
        if ($msg = MatricNumbers::missingCode(Programme::find($data['programme_id']), $school)) {
            return back()->withErrors(['programme_id' => $msg]);
        }
        if ($dup = RegistrationService::findDuplicate($data['surname'], $data['other_names'], $data['dob'])) {
            return back()->withErrors(['surname' => 'Already registered as '.$dup->number.' at '.$dup->school->name.'.']);
        }
        $entry = AcademicSession::findOrFail($data['entry_session_id']);
        if (! Curriculum::forIntake($data['programme_id'], $entry->id)) {
            return back()->withErrors(['entry_session_id' => Curriculum::noneMessage(Programme::find($data['programme_id']), $entry)]);
        }
        $student = RegistrationService::createStudent(collect($data)->except('entry_session_id')->all(), $school, $entry);
        AuditLog::record('student.created', 'student', $student->id, null, $student->toArray());

        return back()->with('success', $student->full_name.' registered with matric number '.$student->matric_no.'.');
    }

    public function update(Request $request, Student $student)
    {
        $this->assertManager($request);
        abort_unless($request->user()->canAccessSchool($student->school_id), 403);
        $data = $request->validate($this->personalRules());
        if ($dup = RegistrationService::findDuplicate($data['surname'], $data['other_names'], $data['dob'], $student->id)) {
            return back()->withErrors(['surname' => 'Another student has the same name and date of birth: '.$dup->number.'.']);
        }
        $before = $student->toArray();
        $student->update($data);
        AuditLog::record('student.updated', 'student', $student->id, $before, $student->fresh()->toArray());

        return back()->with('success', 'Student details saved.');
    }

    public function setStatus(Request $request, Student $student)
    {
        $this->assertManager($request);
        abort_unless($request->user()->canAccessSchool($student->school_id), 403);
        $data = $request->validate(['status' => 'required|in:active,withdrawn,deferred', 'reason' => 'required|string|max:300']);
        $before = $student->status;
        $student->update(['status' => $data['status']]);
        AuditLog::record('student.status', 'student', $student->id, ['status' => $before], ['status' => $data['status']], $data['reason']);

        return back()->with('success', $student->full_name.' is now '.$data['status'].'. Their history is kept.');
    }

    public function show(Request $request, Student $student)
    {
        abort_unless($request->user()->canAccessSchool($student->school_id), 403);
        $student->load(['programme', 'school:id,name,code,letters_enabled', 'entrySession', 'curriculum:id,name,status,programme_id']);
        $regs = CourseRegistration::with(['course', 'score', 'session'])->where('student_id', $student->id)->get();
        $results = SemesterResult::where('student_id', $student->id)->get()->keyBy(fn ($r) => $r->academic_session_id.'-'.$r->semester);
        $semesters = $regs->groupBy(fn ($r) => $r->academic_session_id.'-'.$r->semester)
            ->sortBy(fn ($g) => $g->first()->session->start_year * 10 + $g->first()->semester)
            ->map(function ($g, $key) use ($results) {
                $f = $g->first();

                return [
                    'key' => $key, 'session_id' => $f->academic_session_id, 'session' => $f->session->name, 'semester' => $f->semester,
                    'courses' => $g->sortBy(fn ($r) => [$r->is_carry_over, $r->course->code])->values()->map(fn ($r) => [
                        'code' => $r->course->code, 'title' => $r->course->title, 'cu' => $r->course->credit_units, 'type' => $r->course->type,
                        'carry' => $r->is_carry_over, 'total' => $r->score?->total, 'grade' => $r->score?->special_code ?: $r->score?->grade,
                    ]),
                    'result' => $results[$key] ?? null,
                ];
            })->values();

        return Inertia::render('Students/Show', [
            'student' => $student,
            'enrollments' => Enrollment::with('session:id,name')->where('student_id', $student->id)->get(),
            'semesters' => $semesters,
            'plan' => SemesterPlanner::planFor($student->entrySession),
            'canManage' => $request->user()->isSchoolAdmin() || $request->user()->isKasuAdmin(),
            'canChangeCurriculum' => $request->user()->canManageCurriculum(),
            'curricula' => $request->user()->canManageCurriculum()
                ? Curriculum::where('programme_id', $student->programme_id)->where(fn ($q) => $q->where('status', 'active')->orWhere('id', $student->curriculum_id))->orderBy('name')->get(['id', 'name', 'status'])
                : [],
            'intakeCurriculum' => Curriculum::forIntake($student->programme_id, $student->entry_session_id)?->only(['id', 'name']),
            'isKasuAdmin' => $request->user()->isKasuAdmin(),
            // Letters: buttons only for KASU admins and the college admin of a college with letters enabled.
            'letters' => ($request->user()->isKasuAdmin() || ($request->user()->isSchoolAdmin() && $student->school->letters_enabled)) ? [
                'admission' => \App\Services\LetterService::refusal($request->user(), $student, 'admission'),
                'twc' => \App\Services\LetterService::refusal($request->user(), $student, 'twc'),
                'issued' => \App\Models\Letter::where('student_id', $student->id)->orderByDesc('id')->get()->map(fn ($l) => [
                    'id' => $l->id, 'type_label' => $l->type_label, 'reference' => $l->reference, 'revoked' => $l->isRevoked(),
                    'created_at' => $l->created_at?->format('d M Y'),
                ]),
            ] : null,
        ]);
    }

    /**
     * KASU moves one student to another curriculum (a transfer or a repeating student).
     * Existing registrations and scores are not touched; new levels are registered from the new curriculum.
     */
    public function changeCurriculum(Request $request, Student $student)
    {
        abort_unless($request->user()->canManageCurriculum(), 403, 'Only KASU curriculum managers can change a student\'s curriculum.');
        $data = $request->validate([
            'curriculum_id' => ['required', 'integer', 'exists:curricula,id'],
            'reason' => 'required|string|min:5|max:500',
        ]);
        $curriculum = Curriculum::findOrFail($data['curriculum_id']);
        if ((int) $curriculum->programme_id !== (int) $student->programme_id) {
            return back()->withErrors(['curriculum_id' => 'This curriculum belongs to another programme.']);
        }
        if ($curriculum->status !== 'active') {
            return back()->withErrors(['curriculum_id' => 'Only an active curriculum can be assigned.']);
        }
        $before = $student->curriculum?->only(['id', 'name']);
        $student->update(['curriculum_id' => $curriculum->id]);
        AuditLog::record('student.curriculum_changed', 'student', $student->id, ['curriculum' => $before], ['curriculum' => $curriculum->only(['id', 'name'])], $data['reason']);

        return back()->with('success', $student->full_name.' now follows '.$curriculum->name.'. Existing registrations and scores are unchanged.');
    }

    public function template(Request $request)
    {
        $school = $this->schoolFor($request);
        $programme = Programme::findOrFail($request->integer('programme_id'));
        $session = AcademicSession::current();

        return ExcelService::download(ExcelService::studentTemplate($programme, $school, $session), 'students_'.$school->code.'_'.$programme->code.'.xlsx');
    }

    public function uploadPreview(Request $request)
    {
        $this->assertManager($request);
        $school = $this->schoolFor($request);
        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv|max:5120', 'programme_id' => 'required|exists:programmes,id']);
        $programme = Programme::findOrFail($request->integer('programme_id'));
        abort_unless($school->programmes()->where('programmes.id', $programme->id)->exists(), 422, 'This college does not run that programme.');
        if ($msg = MatricNumbers::missingCode($programme, $school)) {
            return response()->json(['message' => $msg], 422);
        }
        $path = $request->file('file')->store('uploads');
        $parsed = ExcelService::parseStudents(storage_path('app/private/'.$path), $school, $programme);
        $batch = UploadBatch::create([
            'user_id' => $request->user()->id, 'school_id' => $school->id, 'type' => 'students',
            'original_name' => $request->file('file')->getClientOriginalName(), 'file_path' => $path,
            'rows_ok' => count($parsed['rows']), 'rows_failed' => count($parsed['errors']),
            'errors' => $parsed['errors'], 'payload' => $parsed['rows'], 'context' => ['programme_id' => $programme->id],
        ]);

        return response()->json(['batch_id' => $batch->id, 'rows' => $parsed['rows'], 'errors' => $parsed['errors']]);
    }

    public function uploadCommit(Request $request, UploadBatch $batch)
    {
        $this->assertManager($request);
        abort_unless($batch->type === 'students' && $batch->status === 'preview' && $batch->user_id === $request->user()->id, 422, 'This upload has already been saved or discarded.');
        $school = School::findOrFail($batch->school_id);
        $created = [];
        $skipped = [];
        // Rows are numbered in file order; each matric number is issued with the counter row locked.
        DB::transaction(function () use ($batch, $school, &$created, &$skipped) {
            foreach ($batch->payload as $row) {
                if (RegistrationService::findDuplicate($row['surname'], $row['other_names'], $row['dob'])) {
                    continue;
                }
                $entry = AcademicSession::findOrFail($row['entry_session_id']);
                try {
                    $st = RegistrationService::createStudent(collect($row)->only(['programme_id', 'surname', 'other_names', 'sex', 'dob', 'phone', 'email', 'state', 'lga', 'matric_no'])->all(), $school, $entry);
                } catch (\Illuminate\Validation\ValidationException $e) {
                    $skipped[] = trim($row['surname'].' '.$row['other_names']).': '.collect($e->errors())->flatten()->first();

                    continue;
                }
                $created[] = ['reg_no' => $st->matric_no, 'name' => $st->full_name];
            }
            $batch->update(['status' => 'committed']);
        });
        AuditLog::record('students.uploaded', 'upload_batch', $batch->id, null, ['count' => count($created), 'skipped' => $skipped]);

        return response()->json(['created' => $created, 'skipped' => $skipped, 'message' => count($created).' students registered.'.($skipped ? ' '.count($skipped).' not registered: '.implode('; ', $skipped) : '')]);
    }

    /** Register last session's students for this session: Diploma 1 moves to Diploma 2; spillovers return to clear carry-overs. */
    public function promote(Request $request)
    {
        $this->assertManager($request);
        $school = $this->schoolFor($request);
        $data = $request->validate(['session_id' => 'required|exists:academic_sessions,id', 'student_ids' => 'required|array|min:1', 'student_ids.*' => 'integer']);
        $session = AcademicSession::findOrFail($data['session_id']);
        $students = Student::where('school_id', $school->id)->whereIn('id', $data['student_ids'])->get();
        $n = 0;
        $missing = [];
        foreach ($students as $st) {
            try {
                RegistrationService::enroll($st, $session, 2);
            } catch (NoCurriculumException $e) {
                $missing[$e->getMessage()] = true;

                continue;
            }
            if ($st->status === 'graduated') {
                continue;
            }
            $n++;
        }
        ResultCalculator::recomputeStudents($students->pluck('id'));
        AuditLog::record('students.registered_for_session', 'session', $session->id, null, ['students' => $students->pluck('reg_no')]);
        $msg = $n.' students registered for '.$session->name.', with their core courses and carry-overs.';
        if ($missing) {
            return back()->with('error', $msg.' Some students were not registered: '.implode(' ', array_keys($missing)));
        }

        return back()->with('success', $msg);
    }

    public function electives(Request $request)
    {
        $scope = Scope::fromRequest($request, false);
        $user = $request->user();
        $data = ['scope' => $scope?->params(), 'filterOptions' => FilterOptions::for($user)];
        if ($scope) {
            $students = $scope->studentsQuery()->get();
            // One class can hold students of different curricula (e.g. spillovers), so group by curriculum.
            $groups = $students->groupBy(fn ($s) => (int) $s->curriculum_id)->sortKeys()->map(function ($list, $cid) use ($scope) {
                $cur = $cid ? Curriculum::with('electiveRules')->find($cid) : null;
                $courses = $cur ? $cur->courses()->where('level', $scope->level)->where('semester', $scope->semester)->orderBy('code')->get() : collect();

                return [
                    'curriculum' => $cur?->only(['id', 'name', 'status']),
                    'cores' => $courses->where('type', 'core')->values(),
                    'electives' => $courses->where('type', 'elective')->values(),
                    'rule' => $cur?->ruleFor($scope->level, $scope->semester),
                    'student_ids' => $list->pluck('id')->values(),
                ];
            })->values();
            $electiveIds = $groups->flatMap(fn ($g) => $g['electives']->pluck('id'));
            $regs = CourseRegistration::where('academic_session_id', $scope->session->id)->whereIn('course_id', $electiveIds)
                ->whereIn('student_id', $students->pluck('id'))->with('score')->get();
            $carry = CourseRegistration::where('academic_session_id', $scope->session->id)->where('semester', $scope->semester)->where('is_carry_over', true)
                ->whereIn('student_id', $students->pluck('id'))->with('course:id,code,credit_units')->get()->groupBy('student_id')
                ->map(fn ($g) => $g->map(fn ($r) => $r->course->only(['code', 'credit_units']))->values());
            $data += [
                'groups' => $groups,
                'carryOvers' => $carry,
                'students' => $students->map(fn ($s) => $s->only(['id', 'reg_no', 'number', 'full_name', 'curriculum_id'])),
                'selected' => $regs->map(fn ($r) => ['student_id' => $r->student_id, 'course_id' => $r->course_id, 'scored' => (bool) $r->score]),
            ];
        }

        return Inertia::render('Students/Electives', $data);
    }

    public function saveElectives(Request $request)
    {
        $this->assertManager($request);
        $scope = Scope::fromRequest($request);
        $data = $request->validate(['selections' => 'array', 'selections.*.student_id' => 'required|integer', 'selections.*.course_ids' => 'array']);
        $res = RegistrationService::saveElectives($scope, $data['selections'] ?? []);
        $warnings = $res['warnings'];
        $blocked = $res['blocked'];
        $ruleText = $res['rule_text'];
        AuditLog::record('electives.saved', 'batch', $scope->batch()->id, null, $data['selections'] ?? []);
        $msg = 'Electives saved.';
        if ($warnings) {
            $msg .= ' '.count($warnings).' students are outside the allowed elective units of their curriculum (e.g. '.$ruleText.').';
        }
        if ($blocked) {
            $msg .= ' Some electives were kept because they already have scores.';
        }

        return back()->with($warnings ? 'error' : 'success', $msg);
    }
}

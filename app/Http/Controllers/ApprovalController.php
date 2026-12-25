<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\CourseRegistration;
use App\Models\Enrollment;
use App\Models\ResultBatch;
use App\Models\ResultEntryPermission;
use App\Models\SemesterWindow;
use App\Services\ResultCalculator;
use App\Services\SemesterPlanner;
use App\Support\Scope;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ApprovalController extends Controller
{
    /** Every school/programme/level for a session and semester, with its state, progress and whether it is late. */
    public function index(Request $request)
    {
        $user = $request->user();
        $session = $request->integer('session_id') ? AcademicSession::findOrFail($request->integer('session_id')) : AcademicSession::current();
        $semester = in_array($request->integer('semester'), [1, 2]) ? $request->integer('semester') : 1;
        $rows = [];
        if ($session) {
            $groups = Enrollment::where('academic_session_id', $session->id)
                ->join('students', 'students.id', '=', 'enrollments.student_id')
                ->selectRaw('students.school_id, students.programme_id, enrollments.level, count(*) as students')
                ->groupBy('students.school_id', 'students.programme_id', 'enrollments.level')->get();
            $window = SemesterWindow::where('academic_session_id', $session->id)->where('semester', $semester)->first();
            $entry = ResultEntryPermission::mapFor($session->id);
            foreach ($groups as $g) {
                if (! $user->canAccessSchool($g->school_id)) {
                    continue;
                }
                $scope = new Scope(\App\Models\School::find($g->school_id), \App\Models\Programme::find($g->programme_id), $session, $g->level, $semester);
                $regs = $scope->registrationsQuery();
                $total = (clone $regs)->count();
                if ($total === 0) {
                    continue;
                }
                $scored = (clone $regs)->whereHas('score')->count();
                $batch = ResultBatch::where(['school_id' => $g->school_id, 'programme_id' => $g->programme_id, 'academic_session_id' => $session->id, 'level' => $g->level, 'semester' => $semester])->first()
                    ?? new ResultBatch(['school_id' => $g->school_id, 'programme_id' => $g->programme_id, 'academic_session_id' => $session->id, 'level' => $g->level, 'semester' => $semester, 'status' => 'draft']);
                $state = $batch->exists ? $batch->status : ($scored ? 'draft' : 'not_started');
                if ($state === 'draft' && $scored === 0) {
                    $state = 'not_started';
                }
                $rows[] = [
                    'scope' => $scope->params(),
                    'school' => $scope->school->only(['id', 'name', 'code']), 'programme' => $scope->programme->only(['id', 'code', 'name']),
                    'level' => $g->level, 'students' => $g->students, 'registrations' => $total, 'scored' => $scored,
                    'status' => $state, 'comment' => $batch->comment, 'owner' => ($g->level == 2 && $semester == 2) ? 'KASU' : 'College',
                    'late' => $batch->exists ? SemesterPlanner::isLate($batch) : ($window?->deadline && now()->gt($window->deadline)),
                    'submitted_at' => $batch->submitted_at?->toDateTimeString(), 'approved_at' => $batch->approved_at?->toDateTimeString(),
                    'previous_done' => $batch->exists ? SemesterPlanner::previousDone($batch) : true,
                    'result_entry' => ResultEntryPermission::present($entry[$g->school_id] ?? null),
                ];
            }
        }
        usort($rows, fn ($a, $b) => [$a['school']['name'], $a['programme']['code'], $a['level']] <=> [$b['school']['name'], $b['programme']['code'], $b['level']]);

        return Inertia::render('Approvals/Index', [
            'rows' => $rows,
            'filters' => ['session_id' => $session?->id, 'semester' => $semester],
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name']),
            'canSubmit' => $user->isSchoolAdmin(),
            'deadline' => isset($window) ? $window?->deadline?->toDateString() : null,
            'counts' => collect($rows)->countBy('status')->all() + ['late' => collect($rows)->where('late', true)->count()],
        ]);
    }

    protected function missing(Scope $scope): int
    {
        return $scope->registrationsQuery()->whereDoesntHave('score')->count();
    }

    public function submit(Request $request)
    {
        $scope = Scope::fromRequest($request);
        $batch = $scope->batch();
        $user = $request->user();
        abort_if($user->isSchoolOfficer(), 403, 'Only the college admin can submit results.');
        if ($batch->isKasuOwned()) {
            return back()->with('error', 'Diploma 2, Second Semester results are entered and approved by KASU; there is nothing to submit.');
        }
        if ($user->isSchool() && ($msg = ResultEntryPermission::blockMessage($batch->school_id, $batch->academic_session_id))) {
            return back()->with('error', $msg);
        }
        if (! in_array($batch->status, ['draft', 'returned'])) {
            return back()->with('error', 'These results are already '.$batch->status.'.');
        }
        if (! SemesterPlanner::previousDone($batch)) {
            return back()->with('error', 'Submit the previous semester first.');
        }
        if ($n = $this->missing($scope)) {
            return back()->with('error', $n.' scores are still missing. Enter every score (or ABS/INC) before submitting.');
        }
        ResultCalculator::recomputeStudents($scope->studentsQuery()->pluck('id'));
        $batch->update(['status' => 'submitted', 'submitted_by' => $user->id, 'submitted_at' => now()]);
        AuditLog::record('batch.submitted', 'result_batch', $batch->id);

        return back()->with('success', 'Results submitted to KASU for review.');
    }

    public function returnBatch(Request $request)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $scope = Scope::fromRequest($request);
        $data = $request->validate(['comment' => 'required|string|max:1000']);
        $batch = $scope->batch();
        if ($batch->status !== 'submitted') {
            return back()->with('error', 'Only submitted results can be returned.');
        }
        $batch->update(['status' => 'returned', 'comment' => $data['comment']]);
        AuditLog::record('batch.returned', 'result_batch', $batch->id, null, null, $data['comment']);

        return back()->with('success', 'Results returned to the college with your comment.');
    }

    public function approve(Request $request)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $scope = Scope::fromRequest($request);
        $batch = $scope->batch();
        $kasuOwned = $batch->isKasuOwned();
        if ($batch->status === 'approved') {
            return back()->with('error', 'These results are already approved.');
        }
        if (! $kasuOwned && $batch->status !== 'submitted') {
            return back()->with('error', 'The college must submit these results before they can be approved.');
        }
        if (! SemesterPlanner::previousDone($batch)) {
            return back()->with('error', 'The previous semester must be submitted first.');
        }
        if ($n = $this->missing($scope)) {
            return back()->with('error', $n.' scores are still missing.');
        }
        $ids = $scope->studentsQuery()->pluck('id');
        ResultCalculator::recomputeStudents($ids);
        $batch->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'comment' => null,
            'submitted_at' => $batch->submitted_at ?? now(), 'submitted_by' => $batch->submitted_by ?? $request->user()->id]);
        if ($scope->level == 2) {
            foreach (\App\Models\Student::whereIn('id', $ids)->get() as $st) {
                ResultCalculator::evaluateGraduation($st);
            }
        }
        AuditLog::record('batch.approved', 'result_batch', $batch->id);

        return back()->with('success', 'Results approved and locked.');
    }

    public function recalculate(Request $request)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $scope = Scope::fromRequest($request);
        $n = ResultCalculator::recomputeStudents($scope->studentsQuery()->pluck('id'));
        AuditLog::record('batch.recalculated', 'result_batch', $scope->batch()->id);

        return back()->with('success', $n.' students recalculated.');
    }
}

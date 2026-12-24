<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\CourseRegistration;
use App\Models\ResultBatch;
use App\Models\School;
use App\Models\ScoreAmendment;
use App\Models\Student;
use App\Services\SemesterPlanner;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        $user = $request->user();
        $session = AcademicSession::current();
        $schoolScope = fn ($q) => $user->isSchool() ? $q->where('school_id', $user->school_id) : $q;

        $students = $schoolScope(Student::query())->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $session?->id))->count();
        $batches = $schoolScope(ResultBatch::with(['school:id,name,code', 'programme:id,code', 'session:id,name']))->latest('updated_at')->get();
        $late = $batches->filter(fn ($b) => SemesterPlanner::isLate($b))->values();
        $carry = CourseRegistration::where('academic_session_id', $session?->id)->where('is_carry_over', true)
            ->whereHas('student', fn ($q) => $user->isSchool() ? $q->where('school_id', $user->school_id) : $q)->count();

        $map = fn ($b) => [
            'id' => $b->id, 'school' => $b->school->name, 'school_code' => $b->school->code, 'programme' => $b->programme->code,
            'session' => $b->session->name, 'stage' => SemesterPlanner::label($b->level, $b->semester), 'status' => $b->status,
            'comment' => $b->comment, 'updated' => $b->updated_at->diffForHumans(),
            'scope' => ['school_id' => $b->school_id, 'programme_id' => $b->programme_id, 'session_id' => $b->academic_session_id, 'level' => $b->level, 'semester' => $b->semester],
        ];

        return Inertia::render('Dashboard', [
            'stats' => [
                'schools' => $user->isSchool() ? null : School::count(),
                'students' => $students,
                'awaiting' => $batches->where('status', 'submitted')->count(),
                'returned' => $batches->where('status', 'returned')->count(),
                'late' => $late->count(),
                'carry_overs' => $carry,
                'graduated' => $schoolScope(Student::query())->where('status', 'graduated')->count(),
                'amendments' => $user->isKasu() ? ScoreAmendment::where('status', 'pending')->count() : null,
                // Schools KASU has not enabled (or has blocked) for result entry in the current session.
                'entry_blocked' => $user->isKasu() && $session
                    ? \App\Models\ResultEntryPermission::where('academic_session_id', $session->id)->where('enabled', false)->whereIn('school_id', School::select('id'))->count()
                    : null,
            ],
            'awaiting' => $batches->where('status', 'submitted')->take(8)->map($map)->values(),
            'returned' => $batches->where('status', 'returned')->take(8)->map($map)->values(),
            'late' => $late->take(8)->map($map)->values(),
            'recent' => $batches->take(6)->map($map)->values(),
            'plan' => $session?->previous() ? SemesterPlanner::planFor($session->previous()) : null,
            'session' => $session?->only(['id', 'name']),
        ]);
    }
}

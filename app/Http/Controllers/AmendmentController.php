<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CourseRegistration;
use App\Models\ScoreAmendment;
use App\Services\ResultCalculator;
use App\Services\ScoreService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Changing an approved score: a KASU admin requests it with a reason, a different KASU admin approves it. */
class AmendmentController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->isKasu(), 403);
        $status = $request->string('status', 'pending')->toString();

        return Inertia::render('Amendments/Index', [
            'amendments' => ScoreAmendment::with(['score.registration.student.school:id,code,name', 'score.registration.course:id,code,title', 'score.registration.session:id,name', 'requester:id,name', 'decider:id,name'])
                ->when($status !== 'all', fn ($q) => $q->where('status', $status))->latest()->paginate(30)->withQueryString(),
            'filters' => ['status' => $status],
            'mode' => ScoreService::mode(),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $data = $request->validate(['registration_id' => 'required|exists:course_registrations,id', 'reason' => 'required|string|min:10|max:1000']);
        $reg = CourseRegistration::with(['score', 'student', 'course'])->findOrFail($data['registration_id']);
        $batch = ScoreService::batchFor($reg);
        if ($batch->status !== 'approved') {
            throw ValidationException::withMessages(['registration_id' => 'This result is not approved yet; edit the score directly.']);
        }
        abort_unless($reg->score, 422, 'There is no score to amend.');
        [$vals, $err] = ScoreService::normalise($request->only(['ca', 'exam', 'total', 'code']));
        if ($err) {
            throw ValidationException::withMessages(['total' => $err]);
        }
        $a = ScoreAmendment::create([
            'score_id' => $reg->score->id, 'old_values' => $reg->score->only(['ca', 'exam', 'total', 'special_code', 'grade']),
            'new_values' => $vals, 'reason' => $data['reason'], 'requested_by' => $request->user()->id,
        ]);
        AuditLog::record('amendment.requested', 'score', $reg->score->id, $a->old_values, $vals, $data['reason']);

        return back()->with('success', 'Amendment requested. Another KASU admin must approve it.');
    }

    public function decide(Request $request, ScoreAmendment $amendment)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:500']);
        if ($amendment->status !== 'pending') {
            return back()->with('error', 'This amendment has already been decided.');
        }
        if ($amendment->requested_by === $request->user()->id) {
            return back()->with('error', 'You requested this amendment, so a different KASU admin must decide it.');
        }
        $amendment->update(['status' => $data['decision'], 'decided_by' => $request->user()->id, 'decided_at' => now()]);
        if ($data['decision'] === 'approved') {
            $reg = $amendment->score->registration()->with(['student', 'course', 'score'])->first();
            ScoreService::save($reg, $amendment->new_values, $request->user(), 'amendment:'.$amendment->id);
            ResultCalculator::recomputeStudents([$reg->student_id]);
            if (in_array($reg->student->status, ['graduated', 'spillover'])) {
                ResultCalculator::evaluateGraduation($reg->student->fresh());
            }
        }
        AuditLog::record('amendment.'.$data['decision'], 'score', $amendment->score_id, $amendment->old_values, $amendment->new_values, trim($amendment->reason.' '.($data['note'] ?? '')));

        return back()->with('success', 'Amendment '.$data['decision'].'.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Letter;
use App\Models\Programme;
use App\Models\School;
use App\Models\Setting;
use App\Models\Student;
use App\Services\LetterService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Admission and To Whom It May Concern letters (PDF only). */
class LetterController extends Controller
{
    protected function guard(Request $request): void
    {
        $u = $request->user();
        if ($u->isKasuAdmin()) {
            return;
        }
        abort_unless($u->isSchoolAdmin(), 403, 'Only the college admin can generate letters.');
        abort_unless($u->school?->letters_enabled, 403, 'KASU has not enabled letters for your college. Contact the Institute of Education.');
    }

    public function index(Request $request)
    {
        $this->guard($request);
        $u = $request->user();
        $f = $request->only(['school_id', 'programme_id', 'session_id', 'status', 'search']);
        $schoolId = $u->isKasuAdmin() ? ($f['school_id'] ?? null) : $u->school_id;
        $q = Student::with('school', 'programme', 'entrySession')
            ->when($schoolId, fn ($q, $id) => $q->where('school_id', $id))
            ->when($f['programme_id'] ?? null, fn ($q, $id) => $q->where('programme_id', $id))
            ->when($f['session_id'] ?? null, fn ($q, $id) => $q->where('entry_session_id', $id))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('matric_no', 'like', "%$s%")->orWhere('reg_no', 'like', "%$s%")->orWhere('surname', 'like', "%$s%")->orWhere('other_names', 'like', "%$s%")))
            ->when(($f['status'] ?? '') === 'graduated', fn ($q) => $q->where('status', 'graduated'))
            ->when(($f['status'] ?? '') === 'certificate', fn ($q) => $q->whereNotNull('certificate_issued_at'))
            ->when(($f['status'] ?? '') === 'active', fn ($q) => $q->whereIn('status', ['active', 'spillover']))
            ->orderBy('school_id')->orderBy('id');
        $students = $q->paginate(50)->withQueryString();
        $letters = Letter::whereIn('student_id', $students->pluck('id'))->with('generator:id,name')->orderByDesc('id')->get()->groupBy('student_id');
        $students->getCollection()->transform(fn (Student $s) => [
            'id' => $s->id, 'number' => $s->number, 'name' => $s->full_name, 'status' => $s->status,
            'school' => $s->school->code, 'programme' => $s->programme->code, 'entry_session' => $s->entrySession?->name,
            'certificate_issued_at' => $s->certificate_issued_at?->format('d M Y'),
            'admission_refusal' => LetterService::refusal($u, $s, 'admission'),
            'twc_refusal' => LetterService::refusal($u, $s, 'twc'),
            'letters' => ($letters[$s->id] ?? collect())->map(fn ($l) => $this->letterRow($l))->values(),
        ]);

        return Inertia::render('Letters/Index', [
            'students' => $students,
            'filters' => $f,
            'isKasu' => $u->isKasuAdmin(),
            'schools' => $u->isKasuAdmin() ? School::orderBy('name')->get(['id', 'name', 'code', 'letters_enabled']) : [],
            'programmes' => Programme::orderBy('code')->get(['id', 'code', 'name']),
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name']),
            'types' => Letter::TYPES,
        ]);
    }

    public function letterRow(Letter $l): array
    {
        return [
            'id' => $l->id, 'type' => $l->type, 'type_label' => $l->type_label, 'reference' => $l->reference,
            'generated_by' => $l->generator?->name, 'created_at' => $l->created_at?->format('d M Y'),
            'downloads' => $l->downloads, 'revoked' => $l->isRevoked(), 'revoke_reason' => $l->revoke_reason,
            'reissued' => ! empty($l->snapshot['reissued']),
        ];
    }

    /** One letter for one student, streamed as a PDF. */
    public function show(Request $request, Student $student, string $type)
    {
        abort_unless(isset(Letter::TYPES[$type]), 404);
        $student->loadMissing('school');
        $u = $request->user();
        abort_unless($u->isKasuAdmin() || $u->school_id === $student->school_id, 403);
        if ($why = LetterService::refusal($u, $student, $type)) {
            abort(403, $why);
        }
        $letter = LetterService::issue($u, $student, $type);
        $name = str_replace('/', '-', $letter->reference).'.pdf';

        return LetterService::pdf(collect([$letter]), $name)->stream($name);
    }

    /** Every eligible student of a programme and entry session, one letter per page. */
    public function bulk(Request $request)
    {
        $this->guard($request);
        $u = $request->user();
        $data = $request->validate([
            'type' => 'required|in:'.implode(',', array_keys(Letter::TYPES)),
            'programme_id' => 'required|exists:programmes,id',
            'session_id' => 'required|exists:academic_sessions,id',
            'school_id' => 'nullable|exists:schools,id',
        ]);
        $schoolId = $u->isKasuAdmin() ? ($data['school_id'] ?? null) : $u->school_id;
        $students = Student::with('school', 'programme', 'entrySession')
            ->where('programme_id', $data['programme_id'])->where('entry_session_id', $data['session_id'])
            ->when($schoolId, fn ($q, $id) => $q->where('school_id', $id))
            ->orderBy('school_id')->orderBy('id')->get()
            ->filter(fn ($s) => LetterService::refusal($u, $s, $data['type']) === null);
        if ($students->isEmpty()) {
            throw ValidationException::withMessages(['type' => 'No student in this programme and session can get this letter yet.']);
        }
        $letters = $students->map(fn ($s) => LetterService::issue($u, $s, $data['type']))->values();
        $prog = Programme::find($data['programme_id'])->code;
        $session = AcademicSession::find($data['session_id']);
        $name = ($data['type'] === 'twc' ? 'To-Whom-It-May-Concern' : 'Admission-letters').'_'.$prog.'_'.$session->start_year.'.pdf';
        AuditLog::record('letters.bulk', 'programme', (int) $data['programme_id'], null, ['type' => $data['type'], 'session' => $session->name, 'count' => $letters->count()]);

        return LetterService::pdf($letters, $name)->stream($name);
    }

    public function revoke(Request $request, Letter $letter)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $data = $request->validate(['reason' => 'required|string|max:500']);
        abort_if($letter->isRevoked(), 422, 'This letter is already revoked.');
        $letter->update(['revoked_at' => now(), 'revoked_by' => $request->user()->id, 'revoke_reason' => $data['reason']]);
        AuditLog::record('letter.revoked', 'letter', $letter->id, null, ['reference' => $letter->reference, 'reason' => $data['reason']]);

        return back()->with('success', 'Letter '.$letter->reference.' revoked. Verification now shows it as revoked.');
    }

    public function certificate(Request $request, Student $student)
    {
        abort_unless($request->user()->isKasuAdmin(), 403);
        $data = $request->validate(['issued' => 'required|boolean', 'date' => 'nullable|date|before_or_equal:today']);
        $before = ['certificate_issued_at' => $student->certificate_issued_at?->toDateString()];
        $student->update($data['issued']
            ? ['certificate_issued_at' => $data['date'] ?? now(), 'certificate_issued_by' => $request->user()->id]
            : ['certificate_issued_at' => null, 'certificate_issued_by' => null]);
        AuditLog::record($data['issued'] ? 'student.certificate_issued' : 'student.certificate_cleared', 'student', $student->id, $before, ['certificate_issued_at' => $student->certificate_issued_at?->toDateString()]);

        return back()->with('success', $data['issued'] ? 'Certificate marked as issued for '.$student->number.'.' : 'Certificate flag cleared for '.$student->number.'.');
    }

    public function wording()
    {
        return Inertia::render('Admin/Letters/Wording', [
            'wording' => LetterService::wording(),
            'defaults' => LetterService::DEFAULT_WORDING,
            'placeholders' => LetterService::PLACEHOLDERS,
        ]);
    }

    public function updateWording(Request $request)
    {
        $rules = [];
        foreach (array_keys(LetterService::DEFAULT_WORDING) as $k) {
            $rules[$k] = str_ends_with($k, '_body') ? 'required|string|max:5000' : 'required|string|max:200';
        }
        $data = $request->validate($rules);
        $before = LetterService::wording();
        foreach ($data as $k => $v) {
            Setting::put($k, $v);
        }
        AuditLog::record('letters.wording_updated', 'settings', null, $before, $data);

        return back()->with('success', 'Letter wording saved.');
    }
}

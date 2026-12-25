<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Curriculum;
use App\Models\CurriculumIntake;
use App\Models\GradingScale;
use App\Models\Programme;
use App\Models\Signatory;
use App\Services\SemesterPlanner;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SessionController extends Controller
{
    public function index()
    {
        $current = AcademicSession::current();

        return Inertia::render('Admin/Sessions/Index', [
            'sessions' => AcademicSession::with('windows')->orderByDesc('start_year')->get(),
            'plan' => $current?->previous() ? SemesterPlanner::planFor($current->previous()) : null,
            'intakeOptions' => $this->intakeOptions(),
        ]);
    }

    /** For each programme: its active curricula and the curriculum of the latest intake (the default for a new one). */
    protected function intakeOptions(): array
    {
        $latest = AcademicSession::orderByDesc('start_year')->first();

        return Programme::orderBy('name')->with(['curricula' => fn ($q) => $q->where('status', 'active')->orderByDesc('id')])->get()
            ->map(fn ($p) => [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name,
                'curricula' => $p->curricula->map(fn ($c) => $c->only(['id', 'name']))->values(),
                'default' => $this->defaultCurriculum($p->id, $latest),
            ])->all();
    }

    /** The curriculum the previous intake follows, if it is still active. */
    protected function defaultCurriculum(int $programmeId, ?AcademicSession $prev): ?int
    {
        if (! $prev) {
            return null;
        }
        $c = Curriculum::forIntake($programmeId, $prev->id);

        return $c && $c->status === 'active' ? $c->id : null;
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'start_year' => 'required|integer|min:2000|max:2100|unique:academic_sessions,start_year',
            'copy_setup' => 'boolean',
            'intakes' => 'array',
            'intakes.*.programme_id' => 'required|exists:programmes,id',
            'intakes.*.curriculum_id' => 'nullable|exists:curricula,id',
        ]);
        $s = AcademicSession::create(['start_year' => $data['start_year'], 'name' => AcademicSession::nameFor($data['start_year']), 'status' => 'closed']);
        foreach ([1, 2] as $sem) {
            $s->windows()->create(['semester' => $sem]);
        }
        $prev = AcademicSession::where('start_year', '<', $s->start_year)->orderByDesc('start_year')->first();
        if (($data['copy_setup'] ?? true) && $prev) {
            foreach ($prev->gradingScales as $g) {
                GradingScale::create(array_merge($g->only(['min_score', 'max_score', 'grade', 'grade_point']), ['academic_session_id' => $s->id]));
            }
            foreach ($prev->signatories as $sig) {
                Signatory::create(array_merge($sig->only(['name', 'title', 'signature_path', 'position', 'sort']), ['academic_session_id' => $s->id]));
            }
        }
        // Map the new intake of each programme to a curriculum (default: the previous intake's).
        $choices = array_key_exists('intakes', $data)
            ? collect($data['intakes'])->pluck('curriculum_id', 'programme_id')
            : Programme::pluck('id')->mapWithKeys(fn ($id) => [$id => $this->defaultCurriculum($id, $prev)]);
        $mapped = [];
        $unmapped = [];
        foreach (Programme::orderBy('code')->get() as $p) {
            $cur = ($cid = $choices[$p->id] ?? null) ? Curriculum::find($cid) : null;
            if ($cur && (int) $cur->programme_id === (int) $p->id && $cur->status === 'active') {
                CurriculumIntake::create(['programme_id' => $p->id, 'entry_session_id' => $s->id, 'curriculum_id' => $cur->id]);
                $mapped[] = ['programme' => $p->code, 'curriculum' => $cur->name];
            } else {
                $unmapped[] = $p->code;
            }
        }
        if ($s->gradingScales()->count() === 0) {
            foreach (GradingScale::DEFAULT_BANDS as [$min, $max, $g, $p]) {
                GradingScale::create(['academic_session_id' => $s->id, 'min_score' => $min, 'max_score' => $max, 'grade' => $g, 'grade_point' => $p]);
            }
        }
        // Every school starts blocked from result entry in the new session until a KASU admin enables it.
        $blocked = \App\Models\ResultEntryPermission::blockAllFor($s);
        AuditLog::record('session.created', 'session', $s->id, null, $s->toArray() + ['intakes' => $mapped, 'schools_blocked' => $blocked]);

        $msg = 'Session '.$s->name.' created. Result entry is blocked for every college until you enable it on the Affiliated colleges page.';
        if ($prev && ($data['copy_setup'] ?? true)) {
            $msg .= ' Grading scale and signatories copied from '.$prev->name.'.';
        }
        if ($mapped) {
            $msg .= ' New intake mapped: '.collect($mapped)->map(fn ($m) => $m['programme'].' → '.$m['curriculum'])->implode(', ').'.';
        }
        if ($unmapped) {
            $msg .= ' No curriculum yet for the new intake of '.implode(', ', $unmapped).'; colleges cannot register new students there until it is mapped under Intake mapping.';
        }

        return back()->with('success', $msg);
    }

    public function update(Request $request, AcademicSession $session)
    {
        $data = $request->validate([
            'status' => 'required|in:open,closed',
            'is_current' => 'boolean',
            'windows' => 'array',
            'windows.*.semester' => 'required|in:1,2',
            'windows.*.opens_on' => 'nullable|date',
            'windows.*.deadline' => 'nullable|date',
        ]);
        $before = $session->load('windows')->toArray();
        if (! empty($data['is_current'])) {
            AcademicSession::where('id', '!=', $session->id)->update(['is_current' => false]);
        }
        $session->update(['status' => $data['status'], 'is_current' => (bool) ($data['is_current'] ?? false)]);
        foreach ($data['windows'] ?? [] as $w) {
            $session->windows()->updateOrCreate(['semester' => $w['semester']], ['opens_on' => $w['opens_on'] ?: null, 'deadline' => $w['deadline'] ?: null]);
        }
        AuditLog::record('session.updated', 'session', $session->id, $before, $session->fresh('windows')->toArray());

        return back()->with('success', 'Session '.$session->name.' saved.');
    }
}

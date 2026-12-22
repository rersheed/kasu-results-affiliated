<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Curriculum;
use App\Models\CurriculumIntake;
use App\Models\Programme;
use App\Models\Student;
use App\Services\CurriculumEditor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Curricula: the four-semester course structure that each intake follows.
 * KASU admins and users with the manage_curriculum duty change them; others only view.
 */
class CurriculumController extends Controller
{
    public const STAGES = [[1, 1], [1, 2], [2, 1], [2, 2]];

    public function index(Request $request)
    {
        abort_unless($request->user()->isKasu(), 403);
        $programmes = Programme::orderBy('name')
            ->when($request->integer('programme_id'), fn ($q, $id) => $q->where('id', $id))
            ->with(['curricula' => fn ($q) => $q->withCount(['students', 'courses'])->with('intakes.entrySession:id,name,start_year')->orderByDesc('id')])
            ->get();

        return Inertia::render('Admin/Curricula/Index', [
            'programmes' => $programmes->map(fn ($p) => [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name,
                'curricula' => $p->curricula->map(fn ($c) => [
                    'id' => $c->id, 'name' => $c->name, 'status' => $c->status, 'notes' => $c->notes,
                    'students_count' => $c->students_count, 'courses_count' => $c->courses_count,
                    'intakes' => $c->intakes->sortBy('entrySession.start_year')->map(fn ($i) => $i->entrySession->name)->values(),
                ])->values(),
            ]),
            'filters' => ['programme_id' => $request->integer('programme_id') ?: null],
            'allProgrammes' => Programme::orderBy('name')->get(['id', 'code', 'name']),
            'canManage' => $request->user()->canManageCurriculum(),
        ]);
    }

    /** View (everyone allowed to see it) or edit (curriculum managers) the four semesters and elective rules. */
    public function show(Request $request, Curriculum $curriculum)
    {
        $user = $request->user();
        if (! $user->isKasu()) {
            $q = Student::where('curriculum_id', $curriculum->id);
            if ($user->isSchool()) {
                $q->where('school_id', $user->school_id);
            }
            abort_unless($q->exists(), 403, 'You can only view the curriculum of your own students.');
        }
        $curriculum->load(['programme', 'electiveRules', 'intakes.entrySession:id,name,start_year', 'creator:id,name']);

        return Inertia::render('Admin/Curricula/Edit', [
            'curriculum' => array_merge($curriculum->only(['id', 'name', 'notes', 'status', 'programme_id', 'created_at']), [
                'programme' => $curriculum->programme->only(['id', 'code', 'name']),
                'creator' => $curriculum->creator?->name,
                'intakes' => $curriculum->intakes->sortBy('entrySession.start_year')->map(fn ($i) => $i->entrySession->name)->values(),
                'students_count' => $curriculum->students()->count(),
            ]),
            'courses' => $curriculum->courses()->withCount('registrations')->orderBy('level')->orderBy('semester')->orderBy('type')->orderBy('code')->get(),
            'rules' => collect(self::STAGES)->map(function ($st) use ($curriculum) {
                $r = $curriculum->ruleFor($st[0], $st[1]);

                return ['level' => $st[0], 'semester' => $st[1], 'min_units' => $r?->min_units ?? 0, 'max_units' => $r?->max_units];
            }),
            'inUse' => $curriculum->hasRegistrations(),
            'canEdit' => $user->canManageCurriculum() && ! $curriculum->lockReason(),
            'canManage' => $user->canManageCurriculum(),
            'lockReason' => $curriculum->lockReason(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'programme_id' => 'required|exists:programmes,id',
            'name' => ['required', 'string', 'max:150', Rule::unique('curricula')->where('programme_id', $request->integer('programme_id'))],
            'notes' => 'nullable|string|max:1000',
        ]);
        $c = Curriculum::create($data + ['status' => 'draft', 'created_by' => $request->user()->id]);
        AuditLog::record('curriculum.created', 'curriculum', $c->id, null, $c->toArray());

        return redirect()->route('curricula.show', $c)->with('success', $c->name.' created as a draft. Add its courses for all four semesters.');
    }

    public function copy(Request $request, Curriculum $curriculum)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('curricula')->where('programme_id', $curriculum->programme_id)],
        ]);
        $curriculum->load(['courses', 'electiveRules']);
        $copy = $curriculum->copyAs($data['name'], $request->user()->id);
        AuditLog::record('curriculum.copied', 'curriculum', $copy->id, ['from' => $curriculum->only(['id', 'name'])], array_merge($copy->toArray(), ['courses' => $curriculum->courses->count()]));

        return redirect()->route('curricula.show', $copy)->with('success', $curriculum->name.' copied into the draft '.$copy->name.'. Edit it, then activate it.');
    }

    public function update(Request $request, Curriculum $curriculum)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', Rule::unique('curricula')->where('programme_id', $curriculum->programme_id)->ignore($curriculum->id)],
            'notes' => 'nullable|string|max:1000',
        ]);
        $before = $curriculum->only(['name', 'notes']);
        $curriculum->update($data);
        AuditLog::record('curriculum.updated', 'curriculum', $curriculum->id, $before, $curriculum->only(['name', 'notes']));

        return back()->with('success', 'Curriculum saved.');
    }

    public function setStatus(Request $request, Curriculum $curriculum)
    {
        $data = $request->validate(['status' => 'required|in:active,retired']);
        if ($data['status'] === 'active' && ! $curriculum->courses()->exists()) {
            return back()->with('error', 'Add the courses before activating this curriculum.');
        }
        if ($data['status'] === 'retired' && $curriculum->status === 'draft') {
            return back()->with('error', 'A draft has not been used; delete it instead of retiring it.');
        }
        $before = $curriculum->status;
        $curriculum->update(['status' => $data['status']]);
        AuditLog::record('curriculum.'.($data['status'] === 'active' ? 'activated' : 'retired'), 'curriculum', $curriculum->id, ['status' => $before], ['status' => $data['status']]);

        return back()->with('success', $data['status'] === 'active'
            ? $curriculum->name.' is active. Map intakes to it under Intake mapping.'
            : $curriculum->name.' is retired. Its students keep it, but no new intake can be mapped to it.');
    }

    public function destroy(Curriculum $curriculum)
    {
        if ($curriculum->status !== 'draft' || $curriculum->students()->exists() || $curriculum->intakes()->exists()) {
            return back()->with('error', 'Only an unused draft can be deleted.');
        }
        AuditLog::record('curriculum.deleted', 'curriculum', $curriculum->id, $curriculum->load('courses')->toArray(), null);
        $curriculum->delete();

        return redirect()->route('admin.curricula.index')->with('success', 'Draft deleted.');
    }

    public function storeCourse(Request $request, Curriculum $curriculum)
    {
        if ($r = $curriculum->lockReason()) {
            return back()->with('error', $r);
        }
        $data = $request->validate(CurriculumEditor::courseRules($curriculum));
        $register = (bool) ($data['register_existing'] ?? false);
        [$c, $added] = CurriculumEditor::addCourse($curriculum, $data, $register);
        AuditLog::record('course.created', 'course', $c->id, null, $c->toArray() + ['curriculum' => $curriculum->name, 'registered_existing_students' => $added]);

        $msg = 'Course '.$c->code.' added to '.$curriculum->name.'.';
        if ($register && $c->type === 'core') {
            $msg .= ' Registered for '.$added.' existing student'.($added === 1 ? '' : 's').' of this curriculum.';
        }

        return back()->with('success', $msg);
    }

    public function updateCourse(Request $request, Curriculum $curriculum, Course $course)
    {
        abort_unless((int) $course->curriculum_id === (int) $curriculum->id, 404);
        if ($r = $curriculum->lockReason()) {
            return back()->with('error', $r);
        }
        $data = $request->validate(CurriculumEditor::courseRules($curriculum, $course));
        if ($blocked = CurriculumEditor::updateBlocked($course, $data)) {
            return back()->withErrors([$blocked[0] => $blocked[1]]);
        }
        $before = $course->toArray();
        $recalc = CurriculumEditor::updateCourse($course, $data);
        AuditLog::record('course.updated', 'course', $course->id, $before, $course->fresh()->toArray() + ['curriculum' => $curriculum->name, 'students_recalculated' => $recalc]);

        return back()->with('success', 'Course updated.'.($recalc ? ' GPA and CGPA recalculated for '.$recalc.' students.' : ''));
    }

    public function destroyCourse(Curriculum $curriculum, Course $course)
    {
        abort_unless((int) $course->curriculum_id === (int) $curriculum->id, 404);
        if ($r = $curriculum->lockReason()) {
            return back()->with('error', $r);
        }
        if ($r = CurriculumEditor::removeBlocked($course, $curriculum)) {
            return back()->with('error', $r);
        }
        AuditLog::record('course.deleted', 'course', $course->id, $course->toArray() + ['curriculum' => $curriculum->name], null);
        $course->delete();

        return back()->with('success', $course->code.' removed from '.$curriculum->name.'.');
    }

    public function saveRules(Request $request, Curriculum $curriculum)
    {
        if ($r = $curriculum->lockReason()) {
            return back()->with('error', $r);
        }
        $data = $request->validate([
            'rules' => 'array', 'rules.*.level' => 'required|in:1,2', 'rules.*.semester' => 'required|in:1,2',
            'rules.*.min_units' => 'nullable|integer|min:0|max:30', 'rules.*.max_units' => 'nullable|integer|min:0|max:30',
        ]);
        $before = $curriculum->electiveRules()->get(['level', 'semester', 'min_units', 'max_units'])->toArray();
        foreach ($data['rules'] ?? [] as $r) {
            $curriculum->electiveRules()->updateOrCreate(['level' => $r['level'], 'semester' => $r['semester']],
                ['min_units' => $r['min_units'] ?? 0, 'max_units' => $r['max_units'] ?? null]);
        }
        AuditLog::record('elective_rules.saved', 'curriculum', $curriculum->id, $before, $curriculum->electiveRules()->get(['level', 'semester', 'min_units', 'max_units'])->toArray());

        return back()->with('success', 'Elective rules saved.');
    }

    /** Programme × intake (entry session) → curriculum. */
    public function intakes(Request $request)
    {
        abort_unless($request->user()->isKasu(), 403);
        $counts = Student::selectRaw('programme_id, entry_session_id, count(*) as n')->groupBy('programme_id', 'entry_session_id')->get()
            ->mapWithKeys(fn ($r) => [$r->programme_id.'-'.$r->entry_session_id => $r->n]);

        return Inertia::render('Admin/Curricula/Intakes', [
            'programmes' => Programme::orderBy('name')->with(['curricula' => fn ($q) => $q->orderByDesc('id')->select('id', 'programme_id', 'name', 'status')])->get(['id', 'code', 'name']),
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name']),
            'mappings' => CurriculumIntake::get(['programme_id', 'entry_session_id', 'curriculum_id'])
                ->mapWithKeys(fn ($m) => [$m->programme_id.'-'.$m->entry_session_id => $m->curriculum_id]),
            'students' => $counts,
            'canManage' => $request->user()->canManageCurriculum(),
        ]);
    }

    public function saveIntake(Request $request)
    {
        $data = $request->validate([
            'programme_id' => 'required|exists:programmes,id',
            'entry_session_id' => 'required|exists:academic_sessions,id',
            'curriculum_id' => 'nullable|exists:curricula,id',
        ]);
        $programme = Programme::findOrFail($data['programme_id']);
        $session = AcademicSession::findOrFail($data['entry_session_id']);
        $res = CurriculumEditor::mapIntake($programme, $session, ($data['curriculum_id'] ?? null) ? Curriculum::findOrFail($data['curriculum_id']) : null);
        if ($res['error']) {
            return back()->withErrors([$res['error'][0] => $res['error'][1]]);
        }
        AuditLog::record($res['action'], 'programme', $programme->id, $res['before'], $res['after']);

        return back()->with('success', $res['message']);
    }
}

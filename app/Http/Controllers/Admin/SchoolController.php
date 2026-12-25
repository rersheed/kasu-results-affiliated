<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\ResultEntryPermission;
use App\Models\Programme;
use App\Models\School;
use App\Services\Accounts;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class SchoolController extends Controller
{
    public function index(Request $request)
    {
        $q = School::with('programmes:id,code,name')->withCount(['students', 'users'])->orderBy('name');
        if ($s = $request->string('search')->toString()) {
            $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('code', 'like', "%$s%"));
        }
        // Result entry status for the chosen session (default: the current one).
        $session = $request->integer('session_id') ? AcademicSession::find($request->integer('session_id')) : AcademicSession::current();
        $entry = $session ? ResultEntryPermission::mapFor($session->id) : collect();
        $schools = $q->get()->map(fn ($school) => $school->toArray() + ['result_entry' => ResultEntryPermission::present($entry[$school->id] ?? null)]);
        $filter = $request->string('entry')->toString();
        if (in_array($filter, ['blocked', 'enabled'], true)) {
            $schools = $schools->filter(fn ($s) => $s['result_entry']['enabled'] === ($filter === 'enabled'))->values();
        }

        return Inertia::render('Admin/Schools/Index', [
            'schools' => $schools->values(),
            'programmes' => Programme::orderBy('name')->get(['id', 'name', 'code']),
            'filters' => ['search' => $request->string('search')->toString(), 'entry' => $filter ?: null, 'session_id' => $session?->id],
            'entrySession' => $session?->only(['id', 'name']),
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(Accounts::schoolRules() + Accounts::firstAdminRules());
        [$school, $user, $password] = Accounts::createSchool($data);
        Accounts::sendLogin($user, $password, $school);
        AuditLog::record('school.created', 'school', $school->id, null, $school->toArray());

        return back()->with('success', 'College registered and its login sent to '.$user->email.'.')
            ->with('credentials', ['email' => $user->email, 'password' => $password, 'school' => $school->name]);
    }

    public function update(Request $request, School $school)
    {
        $data = $request->validate(Accounts::schoolRules($school) + ['status' => 'in:active,suspended']);
        $before = $school->toArray();
        Accounts::updateSchool($school, $data + ['programme_ids' => []]);
        AuditLog::record('school.updated', 'school', $school->id, $before, $school->fresh()->toArray());

        return back()->with('success', 'College updated.');
    }

    public function resetLogin(School $school)
    {
        $user = $school->users()->where('role', 'school_admin')->orderBy('id')->firstOrFail();
        $password = Accounts::temporaryPassword();
        $user->forceFill(['remember_token' => Str::random(60)]);
        $user->update(['password' => $password, 'must_change_password' => true, 'is_active' => true]);
        $user->deleteSessions();
        Accounts::sendLogin($user, $password, $school);
        AuditLog::record('school.login_reset', 'user', $user->id);

        return back()->with('success', 'A new password was sent to '.$user->email.'.')
            ->with('credentials', ['email' => $user->email, 'password' => $password, 'school' => $school->name]);
    }
}

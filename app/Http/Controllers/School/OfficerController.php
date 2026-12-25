<?php

namespace App\Http\Controllers\School;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\School;
use App\Models\User;
use App\Services\Accounts;
use App\Services\SchoolOfficers;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** "Result officers" under My school: the school admin adds officers and assigns their courses per session. */
class OfficerController extends Controller
{
    protected function school(Request $request): School
    {
        $user = $request->user();
        abort_unless($user->isSchoolAdmin() && $user->school_id, 403, 'Only the college admin can manage result officers.');

        return $user->school;
    }

    /** An officer of the signed-in admin's school, or 403. */
    protected function officer(Request $request, User $user): User
    {
        $school = $this->school($request);
        abort_unless($user->isSchoolOfficer() && (int) $user->school_id === (int) $school->id, 403, 'This officer belongs to another college.');

        return $user;
    }

    protected function session(Request $request): AcademicSession
    {
        $id = $request->integer('session_id');

        return $id ? AcademicSession::findOrFail($id) : (AcademicSession::current() ?? AcademicSession::orderByDesc('start_year')->firstOrFail());
    }

    /** programme_id => [codes] from the form, checked against the school's curricula. */
    protected function courses(Request $request, School $school): array
    {
        $request->validate(['courses' => 'array', 'courses.*' => 'array', 'courses.*.*' => 'string|max:20']);
        $byProgramme = collect($request->input('courses', []))->map(fn ($codes) => array_values(array_filter((array) $codes)))->filter()->all();
        if ($errors = SchoolOfficers::invalidCodes($school, $byProgramme)) {
            throw ValidationException::withMessages(['courses' => $errors[0]]);
        }

        return $byProgramme;
    }

    public function index(Request $request)
    {
        $school = $this->school($request);
        $session = $this->session($request);
        $officers = SchoolOfficers::of($school)->orderBy('name')->get(['id', 'name', 'email', 'phone', 'is_active', 'must_change_password', 'created_at']);
        $prev = $session->previous();

        return Inertia::render('School/Officers', [
            'school' => $school->only(['id', 'name', 'code']),
            'session' => $session->only(['id', 'name']),
            'sessions' => AcademicSession::orderByDesc('start_year')->get(['id', 'name']),
            'previousSession' => $prev?->only(['id', 'name']),
            'canCopy' => $prev && SchoolOfficers::of($school)->whereHas('officerCourses', fn ($q) => $q->where('academic_session_id', $prev->id))->exists(),
            'programmes' => SchoolOfficers::courseOptions($school),
            'officers' => $officers->map(fn ($o) => $o->toArray() + ['courses' => (object) SchoolOfficers::assignments($o, $session->id)])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $school = $this->school($request);
        $session = $this->session($request);
        $data = $request->validate(SchoolOfficers::rules());
        $courses = $this->courses($request, $school);
        [$officer, $password] = SchoolOfficers::create($school, $data);
        [, $after] = SchoolOfficers::syncCourses($officer, $session->id, $courses, $request->user());
        Accounts::sendLogin($officer, $password, $school);
        AuditLog::record('school.officer_added', 'user', $officer->id, null, $officer->only(['name', 'email', 'role']) + ['session' => $session->name, 'courses' => $after]);

        return back()->with('success', $officer->name.' can now sign in. The login was sent to '.$officer->email.'.')
            ->with('credentials', ['email' => $officer->email, 'password' => $password, 'school' => $school->name]);
    }

    public function update(Request $request, User $user)
    {
        $officer = $this->officer($request, $user);
        $session = $this->session($request);
        $data = $request->validate(SchoolOfficers::rules($officer));
        $courses = $this->courses($request, $officer->school);
        $before = $officer->only(['name', 'email', 'phone']);
        SchoolOfficers::update($officer, $data);
        [$oldCourses, $newCourses] = SchoolOfficers::syncCourses($officer, $session->id, $courses, $request->user());
        AuditLog::record('school.officer_updated', 'user', $officer->id, $before + ['courses' => $oldCourses], $officer->only(['name', 'email', 'phone']) + ['session' => $session->name, 'courses' => $newCourses]);

        return back()->with('success', 'Officer saved.');
    }

    public function toggle(Request $request, User $user)
    {
        $officer = $this->officer($request, $user);
        SchoolOfficers::update($officer, ['is_active' => ! $officer->is_active]);
        AuditLog::record($officer->is_active ? 'school.officer_activated' : 'school.officer_deactivated', 'user', $officer->id, null, ['is_active' => $officer->is_active]);

        return back()->with('success', $officer->is_active ? $officer->name.' can sign in again.' : $officer->name.' was deactivated and signed out.');
    }

    public function resetPassword(Request $request, User $user)
    {
        $officer = $this->officer($request, $user);
        $password = Accounts::temporaryPassword();
        $officer->forceFill(['remember_token' => Str::random(60), 'locked_until' => null]);
        $officer->update(['password' => $password, 'must_change_password' => true]);
        $officer->deleteSessions();
        Accounts::sendLogin($officer, $password, $officer->school);
        AuditLog::record('school.officer_password_reset', 'user', $officer->id);

        return back()->with('success', 'A new temporary password was sent to '.$officer->email.'.')
            ->with('credentials', ['email' => $officer->email, 'password' => $password, 'school' => $officer->school->name]);
    }

    public function copy(Request $request)
    {
        $school = $this->school($request);
        $session = $this->session($request);
        $n = SchoolOfficers::copyFromPrevious($school, $session, $request->user());

        return back()->with($n ? 'success' : 'error', $n
            ? $n.' course assignments copied from '.$session->previous()->name.'.'
            : 'Nothing to copy: no officer had courses in the previous session, or every officer already has courses for '.$session->name.'.');
    }
}

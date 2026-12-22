<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\School;
use App\Models\User;
use App\Services\Accounts;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $q = User::with(['school:id,name,code', 'assignments'])->orderBy('role')->orderBy('name');
        if ($r = $request->string('role')->toString()) {
            $q->where('role', $r);
        }

        return Inertia::render('Admin/Users/Index', [
            'users' => $q->get(),
            'roles' => User::ROLES,
            'schools' => School::orderBy('name')->get(['id', 'name', 'code']),
            'courses' => Course::with(['programme:id,code', 'curriculum:id,name'])->orderByDesc('curriculum_id')->orderBy('code')->get(['id', 'code', 'title', 'programme_id', 'curriculum_id']),
            'filters' => ['role' => $request->string('role')->toString()],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(Accounts::staffRules());
        [$user, $password] = Accounts::createStaff($data);
        AuditLog::record('user.created', 'user', $user->id, null, $user->only(['name', 'email', 'role', 'school_id', 'can_manage_curriculum']));

        return back()->with('success', 'User created.')->with('credentials', ['email' => $user->email, 'password' => $password]);
    }

    public function update(Request $request, User $user)
    {
        $data = $request->validate(Accounts::staffRules($user));
        $before = $user->only(['name', 'email', 'role', 'school_id', 'is_active', 'can_manage_curriculum']);
        if ($error = Accounts::updateStaff($user, $data + ['assignments' => []], $request->user())) {
            return back()->with('error', $error);
        }
        AuditLog::record('user.updated', 'user', $user->id, $before, $user->only(['name', 'email', 'role', 'school_id', 'is_active', 'can_manage_curriculum']));

        return back()->with('success', 'User updated.');
    }

    public function resetPassword(User $user)
    {
        $password = Accounts::temporaryPassword();
        $user->forceFill(['remember_token' => Str::random(60), 'locked_until' => null]);
        $user->update(['password' => $password, 'must_change_password' => true]);
        $user->deleteSessions();
        AuditLog::record('user.password_reset', 'user', $user->id);

        return back()->with('success', 'Password reset.')->with('credentials', ['email' => $user->email, 'password' => $password]);
    }
}

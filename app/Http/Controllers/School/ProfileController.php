<?php

namespace App\Http\Controllers\School;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\School;
use App\Models\User;
use App\Services\Accounts;
use App\Support\Media;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ProfileController extends Controller
{
    protected function school(Request $request): School
    {
        $user = $request->user();
        abort_unless($user->isSchoolAdmin() && $user->school_id, 403);

        return $user->school;
    }

    public function show(Request $request)
    {
        $school = $this->school($request)->load('programmes:id,name,code');

        return Inertia::render('School/Profile', [
            'school' => array_merge($school->toArray(), ['logo_url' => Media::url($school->logo_path)]),
            'users' => $school->users()->where('role', 'school_admin')->orderBy('id')->get(['id', 'name', 'email', 'phone', 'is_active', 'created_at']),
        ]);
    }

    public function update(Request $request)
    {
        $school = $this->school($request);
        $data = $request->validate([
            'address' => 'nullable|string|max:255', 'lga' => 'nullable|string|max:100', 'state' => 'nullable|string|max:100',
            'email' => 'required|email|max:150', 'phone' => 'nullable|string|max:30',
            'head_name' => 'nullable|string|max:150', 'contact_person' => 'nullable|string|max:150',
            'logo' => 'nullable|image|mimes:png,jpg,jpeg|max:1024',
        ]);
        $before = $school->toArray();
        $upd = collect($data)->except('logo')->all();
        if ($request->hasFile('logo')) {
            $upd['logo_path'] = Media::store($request->file('logo'), 'school-logos', 'logo');
        }
        $school->update($upd);
        AuditLog::record('school.profile_updated', 'school', $school->id, $before, $school->fresh()->toArray());

        return back()->with('success', 'College profile saved.');
    }

    public function addUser(Request $request)
    {
        $school = $this->school($request);
        if (! $school->allow_extra_users) {
            return back()->with('error', 'KASU has not allowed extra users for this college.');
        }
        $data = $request->validate(['name' => 'required|string|max:150', 'email' => 'required|email|unique:users,email', 'phone' => 'nullable|string|max:30']);
        [$u, $password] = Accounts::addSchoolUser($school, $data);
        AuditLog::record('school.user_added', 'user', $u->id, null, $u->only(['name', 'email']));

        return back()->with('success', 'User added.')->with('credentials', ['email' => $u->email, 'password' => $password]);
    }

    public function toggleUser(Request $request, User $user)
    {
        $school = $this->school($request);
        abort_unless($user->school_id === $school->id && $user->isSchoolAdmin() && $user->id !== $request->user()->id, 403);
        $user->update(['is_active' => ! $user->is_active]);
        if (! $user->is_active) {
            $user->deleteSessions();
        }
        AuditLog::record('school.user_toggled', 'user', $user->id, null, ['is_active' => $user->is_active]);

        return back()->with('success', $user->is_active ? 'User activated.' : 'User deactivated.');
    }
}

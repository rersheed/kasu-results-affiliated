<?php

namespace App\Services;

use App\Models\OfficerAssignment;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Schools, their logins and KASU staff accounts. The single "Add" forms and the Excel imports
 * both go through here, so they use the same validation rules and the same steps.
 */
class Accounts
{
    public const SCHOOL_FIELDS = ['name', 'short_name', 'code', 'address', 'lga', 'state', 'email', 'phone', 'allow_extra_users'];

    public static function schoolRules(?School $school = null): array
    {
        return [
            'name' => 'required|string|max:200',
            'short_name' => 'nullable|string|max:80',
            'code' => ['required', 'alpha_num', 'max:10', Rule::unique('schools', 'code')->ignore($school?->id)],
            'address' => 'nullable|string|max:255',
            'lga' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'email' => 'required|email|max:150',
            'phone' => 'nullable|string|max:30',
            'programme_ids' => 'array',
            'programme_ids.*' => 'exists:programmes,id',
            'allow_extra_users' => 'boolean',
        ];
    }

    public static function firstAdminRules(): array
    {
        return [
            'admin_name' => 'required|string|max:150',
            'admin_email' => 'required|email|unique:users,email',
        ];
    }

    /** @return array{0: School, 1: User, 2: string} the school, its first admin and the temporary password */
    public static function createSchool(array $data): array
    {
        $school = School::create(collect($data)->only(self::SCHOOL_FIELDS)->put('code', strtoupper($data['code']))->all());
        $school->programmes()->sync($data['programme_ids'] ?? []);
        // A new school cannot enter results until KASU enables it for the session.
        \App\Models\ResultEntryPermission::blockNewSchool($school);
        $password = static::temporaryPassword();
        $user = User::create([
            'name' => $data['admin_name'], 'email' => $data['admin_email'], 'password' => $password,
            'role' => 'school_admin', 'school_id' => $school->id, 'must_change_password' => true,
        ]);

        return [$school, $user, $password];
    }

    public static function updateSchool(School $school, array $data): School
    {
        $school->update(collect($data)->except(['programme_ids', 'admin_name', 'admin_email'])->put('code', strtoupper($data['code']))->all());
        if (array_key_exists('programme_ids', $data)) {
            $school->programmes()->sync($data['programme_ids'] ?? []);
        }

        return $school;
    }

    public static function addSchoolUser(School $school, array $data): array
    {
        $password = static::temporaryPassword();
        $u = User::create(array_merge(collect($data)->only(['name', 'email', 'phone'])->all(), [
            'password' => $password, 'role' => 'school_admin', 'school_id' => $school->id, 'must_change_password' => true,
        ]));

        return [$u, $password];
    }

    public static function temporaryPassword(): string
    {
        return Str::password(10, symbols: false);
    }

    public static function sendLogin(User $user, string $password, ?School $school = null): void
    {
        $for = $school ? ' for '.$school->name : '';
        try {
            Mail::raw('Your '.config('app.name')." account{$for} is ready.\n\nLogin: ".url('/login')."\nEmail: {$user->email}\nTemporary password: {$password}\n\nYou will be asked to change the password when you first log in.", function ($m) use ($user) {
                $m->to($user->email)->subject('Your result portal login');
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ---------- KASU staff ----------

    public static function staffRules(?User $user = null): array
    {
        return [
            'name' => 'required|string|max:150',
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user?->id)],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
            'school_id' => 'nullable|required_if:role,school_admin,school_officer|exists:schools,id',
            'phone' => 'nullable|string|max:30',
            'is_active' => 'boolean',
            'can_manage_curriculum' => 'boolean',
            'assignments' => 'array',
            'assignments.*.school_id' => 'nullable|exists:schools,id',
            'assignments.*.course_id' => 'nullable|exists:courses,id',
        ];
    }

    /** @return array{0: User, 1: string} */
    public static function createStaff(array $data): array
    {
        $password = static::temporaryPassword();
        $user = User::create(array_merge(collect($data)->except('assignments')->all(), [
            'password' => $password, 'must_change_password' => true,
            'school_id' => in_array($data['role'], User::SCHOOL_ROLES, true) ? $data['school_id'] : null,
            'can_manage_curriculum' => static::curriculumDuty($data),
        ]));
        static::syncAssignments($user, $data['assignments'] ?? []);

        return [$user, $password];
    }

    /** Returns an error message instead of saving when an admin would lock themselves out. */
    public static function updateStaff(User $user, array $data, User $actor): ?string
    {
        if ($user->id === $actor->id && ($data['role'] !== $user->role || ! ($data['is_active'] ?? true))) {
            return 'You cannot change your own role or deactivate yourself.';
        }
        $data += ['can_manage_curriculum' => $user->can_manage_curriculum, 'school_id' => $user->school_id];
        $user->update(array_merge(collect($data)->except('assignments')->all(), [
            'school_id' => in_array($data['role'], User::SCHOOL_ROLES, true) ? $data['school_id'] : null,
            'can_manage_curriculum' => static::curriculumDuty($data),
        ]));
        if (array_key_exists('assignments', $data)) {
            static::syncAssignments($user, $data['assignments'] ?? []);
        }
        if (! $user->is_active) {
            $user->deleteSessions(); // a deactivated user is signed out everywhere at once
        }

        return null;
    }

    /** The manage_curriculum duty is for KASU staff only; school users only view their students' curriculum. */
    public static function curriculumDuty(array $data): bool
    {
        return in_array($data['role'], ['super_admin', 'kasu_admin', 'kasu_officer']) && (bool) ($data['can_manage_curriculum'] ?? false);
    }

    public static function syncAssignments(User $user, array $rows): void
    {
        OfficerAssignment::where('user_id', $user->id)->delete();
        if ($user->role !== 'kasu_officer') {
            return;
        }
        foreach ($rows as $r) {
            if (($r['school_id'] ?? null) || ($r['course_id'] ?? null)) {
                OfficerAssignment::create(['user_id' => $user->id, 'school_id' => $r['school_id'] ?? null, 'course_id' => $r['course_id'] ?? null]);
            }
        }
    }
}

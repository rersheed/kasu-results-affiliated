<?php

namespace App\Services\Imports;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\School;
use App\Models\User;
use App\Services\Accounts;

/** KASU staff accounts (super admin only). Duties apply to result officers. */
class StaffImport extends Importer
{
    public const KASU_ROLES = ['super_admin', 'kasu_admin', 'kasu_officer'];

    public static function type(): string
    {
        return 'staff';
    }

    public function title(): string
    {
        return 'KASU staff users';
    }

    public function headers(): array
    {
        return [
            'name' => 'Name', 'email' => 'Email', 'phone' => 'Phone', 'role' => 'Role', 'active' => 'Active (Yes/No)',
            'schools' => 'Officer colleges (college codes, comma-separated)', 'courses' => 'Officer courses (course codes, comma-separated)',
        ];
    }

    public function requiredColumns(): array
    {
        return ['name', 'email', 'role'];
    }

    public function exampleRow(): array
    {
        return ['name' => 'Example Officer', 'email' => 'officer.example@kasu.edu.ng', 'phone' => '08030000000', 'role' => User::ROLES['kasu_officer'], 'active' => 'Yes', 'schools' => '', 'courses' => ''];
    }

    public function intro(): array
    {
        return [
            'A new email creates an account with a temporary password (shown once after saving; it must be changed at first login).',
            'An existing email updates the name, phone, role, active status and duties. Officer duties: leave both blank for all colleges and courses.',
        ];
    }

    public function lists(): array
    {
        return ['role' => array_map(fn ($r) => User::ROLES[$r], self::KASU_ROLES), 'active' => ['Yes', 'No']];
    }

    public function referenceLists(): array
    {
        return ['College codes' => School::orderBy('code')->pluck('code')->all()];
    }

    public function currentRows(): ?array
    {
        return User::with(['assignments'])->whereIn('role', self::KASU_ROLES)->orderBy('role')->orderBy('name')->get()->map(fn ($u) => [
            'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'role' => User::ROLES[$u->role], 'active' => $u->is_active === false ? 'No' : 'Yes',
            'schools' => $this->duty($u)['schools'], 'courses' => $this->duty($u)['courses'],
        ])->all();
    }

    public function authorize(): void
    {
        abort_unless($this->user->isSuperAdmin(), 403, 'Only the super admin can import staff users.');
    }

    public function needsPasswordConfirm(): bool
    {
        return true;
    }

    protected function duty(User $u): array
    {
        $a = $u->assignments;

        return [
            'schools' => School::whereIn('id', $a->pluck('school_id')->filter())->orderBy('code')->pluck('code')->implode(', '),
            'courses' => Course::whereIn('id', $a->pluck('course_id')->filter())->orderBy('code')->pluck('code')->unique()->implode(', '),
        ];
    }

    protected static function role(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        foreach (self::KASU_ROLES as $r) {
            if (strcasecmp($v, $r) === 0 || strcasecmp($v, User::ROLES[$r]) === 0) {
                return $r;
            }
        }

        return 'invalid';
    }

    protected function validateRow(array $row): array
    {
        $errors = [];
        $email = $row['email'] !== null ? mb_strtolower($row['email']) : null;
        $existing = $email ? User::where('email', $email)->first() : null;
        if ($existing && ! $existing->isKasu()) {
            $errors[] = 'Email already used by a college account';
            $existing = null;
        }
        $role = static::role($row['role']);
        if ($role === 'invalid') {
            $errors[] = 'Role must be one of: '.implode(', ', array_map(fn ($r) => User::ROLES[$r], self::KASU_ROLES));
        }
        $active = static::yesNo($row['active'] ?? null);
        if ($active === 'invalid') {
            $errors[] = 'Active must be Yes or No';
        }
        $assignments = [];
        foreach (static::codeList($row['schools'] ?? null) as $code) {
            $id = School::where('code', $code)->value('id');
            $id ? $assignments[] = ['school_id' => $id] : $errors[] = 'College code '.$code.' does not exist';
        }
        foreach (static::codeList($row['courses'] ?? null) as $code) {
            $ids = Course::where('code', $code)->pluck('id');
            if ($ids->isEmpty()) {
                $errors[] = 'Course code '.$code.' does not exist';
            }
            foreach ($ids as $id) {
                $assignments[] = ['course_id' => $id];
            }
        }
        $data = [
            'name' => $row['name'], 'email' => $email, 'phone' => $row['phone'] ?? null, 'role' => $role,
            'is_active' => $active === null ? ($existing ? (bool) ($existing->is_active ?? true) : true) : $active,
            'assignments' => $assignments,
        ];
        // The same rules as the Add user / Edit user form.
        $errors = array_merge($errors, $this->check($data, Accounts::staffRules($existing), [
            'email.unique' => 'Email already used by another account',
        ]));
        if (! $errors && $existing && $existing->id === $this->user->id && ($role !== $existing->role || ! $data['is_active'])) {
            $errors[] = 'You cannot change your own role or deactivate yourself';
        }
        $data['_existing'] = $existing;

        return [$data, $errors];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['email'];
    }

    protected function label(array $data, array $raw): string
    {
        return trim(($raw['name'] ?? '').' <'.($raw['email'] ?? '').'>');
    }

    protected function codes(array $assignments): array
    {
        return [
            'schools' => School::whereIn('id', array_filter(array_column($assignments, 'school_id')))->orderBy('code')->pluck('code')->implode(', '),
            'courses' => Course::whereIn('id', array_filter(array_column($assignments, 'course_id')))->orderBy('code')->pluck('code')->unique()->implode(', '),
        ];
    }

    protected function compare(mixed $existing, array $data): array
    {
        $old = $this->duty($existing);
        $new = $data['role'] === 'kasu_officer' ? $this->codes($data['assignments']) : ['schools' => '', 'courses' => ''];

        return [
            'Name' => [$existing->name, $data['name']], 'Phone' => [$existing->phone, $data['phone']],
            'Role' => [User::ROLES[$existing->role], User::ROLES[$data['role']]],
            'Active' => [$existing->is_active !== false, (bool) $data['is_active']],
            'Officer colleges' => [$old['schools'], $new['schools']], 'Officer courses' => [$old['courses'], $new['courses']],
        ];
    }

    protected function warnings(array $data, mixed $existing): array
    {
        return $data['role'] !== 'kasu_officer' && $data['assignments'] ? ['Duties are only used for result officers, so they are ignored for this role'] : [];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        $fields = ['name', 'email', 'role', 'school_id', 'is_active', 'can_manage_curriculum'];
        if ($existing) {
            $before = $existing->only($fields);
            Accounts::updateStaff($existing, $data, $this->user);
            AuditLog::record('user.updated', 'user', $existing->id, $before, $existing->only($fields) + ['via' => 'excel']);

            return null;
        }
        [$user, $password] = Accounts::createStaff($data + ['school_id' => null, 'can_manage_curriculum' => false]);
        AuditLog::record('user.created', 'user', $user->id, null, $user->only($fields) + ['via' => 'excel']);

        return ['name' => $user->name, 'email' => $user->email, 'password' => $password, 'for' => User::ROLES[$user->role]];
    }
}

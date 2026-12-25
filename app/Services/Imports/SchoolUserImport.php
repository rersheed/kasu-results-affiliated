<?php

namespace App\Services\Imports;

use App\Models\AuditLog;
use App\Models\School;
use App\Models\User;
use App\Services\Accounts;
use Illuminate\Validation\Rule;

/** Extra users of the signed-in school admin's school (only if KASU allows extra users). */
class SchoolUserImport extends Importer
{
    public static function type(): string
    {
        return 'school-users';
    }

    public function school(): School
    {
        return $this->user->school;
    }

    public function schoolId(): ?int
    {
        return $this->user->school_id;
    }

    public function title(): string
    {
        return 'College users';
    }

    public function headers(): array
    {
        return ['name' => 'Name', 'email' => 'Email', 'phone' => 'Phone'];
    }

    public function requiredColumns(): array
    {
        return ['name', 'email'];
    }

    public function exampleRow(): array
    {
        return ['name' => 'Example Staff', 'email' => 'staff@example-school.example', 'phone' => '08030000000'];
    }

    public function intro(): array
    {
        return ['College: '.$this->school()->name.'. New emails get a login with a temporary password (shown once after saving; it must be changed at first login). Existing users of your college get their name and phone updated.'];
    }

    public function currentRows(): ?array
    {
        return $this->school()->users()->where('role', 'school_admin')->orderBy('id')->get()->map(fn ($u) => ['name' => $u->name, 'email' => $u->email, 'phone' => $u->phone])->all();
    }

    public function authorize(): void
    {
        abort_unless($this->user->isSchoolAdmin() && $this->user->school_id, 403);
        abort_unless($this->school()->allow_extra_users, 403, 'KASU has not allowed extra users for this college.');
    }

    protected function validateRow(array $row): array
    {
        $errors = [];
        $email = $row['email'] !== null ? mb_strtolower($row['email']) : null;
        $existing = $email ? User::where('email', $email)->first() : null;
        if ($existing && ((int) $existing->school_id !== (int) $this->user->school_id || ! $existing->isSchoolAdmin())) {
            $errors[] = 'Email already used by another account';
            $existing = null;
        }
        $data = ['name' => $row['name'], 'email' => $email, 'phone' => $row['phone'] ?? null];
        // The same rules as the Add user form on the school profile.
        $errors = array_merge($errors, $this->check($data, [
            'name' => 'required|string|max:150',
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($existing?->id)],
            'phone' => 'nullable|string|max:30',
        ], ['email.unique' => 'Email already used by another account']));
        $data['_existing'] = $existing;

        return [$data, array_values(array_unique($errors))];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['email'];
    }

    protected function label(array $data, array $raw): string
    {
        return trim(($raw['name'] ?? '').' <'.($raw['email'] ?? '').'>');
    }

    protected function compare(mixed $existing, array $data): array
    {
        return ['Name' => [$existing->name, $data['name']], 'Phone' => [$existing->phone, $data['phone']]];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        if ($existing) {
            $before = $existing->only(['name', 'phone']);
            $existing->update(['name' => $data['name'], 'phone' => $data['phone']]);
            AuditLog::record('school.user_updated', 'user', $existing->id, $before, $existing->only(['name', 'phone']) + ['via' => 'excel']);

            return null;
        }
        [$u, $password] = Accounts::addSchoolUser($this->school(), $data);
        AuditLog::record('school.user_added', 'user', $u->id, null, $u->only(['name', 'email']) + ['via' => 'excel']);

        return ['name' => $u->name, 'email' => $u->email, 'password' => $password, 'for' => $this->school()->name];
    }
}

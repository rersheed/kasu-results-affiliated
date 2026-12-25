<?php

namespace App\Services\Imports;

use App\Models\AuditLog;
use App\Models\Programme;
use App\Models\School;
use App\Services\Accounts;

class SchoolImport extends Importer
{
    protected ?array $programmes = null;

    public static function type(): string
    {
        return 'schools';
    }

    public function title(): string
    {
        return 'Colleges';
    }

    public function headers(): array
    {
        return [
            'name' => 'College name', 'short_name' => 'Short name', 'code' => 'College code', 'address' => 'Address',
            'lga' => 'LGA', 'state' => 'State', 'email' => 'College email', 'phone' => 'Phone',
            'programmes' => 'Programme codes (comma-separated)', 'allow_extra_users' => 'Allow extra users (Yes/No)',
            'admin_name' => 'First admin name', 'admin_email' => 'First admin email',
        ];
    }

    public function requiredColumns(): array
    {
        return ['name', 'code', 'email', 'programmes', 'admin_name', 'admin_email'];
    }

    public function exampleRow(): array
    {
        return [
            'name' => 'Example College of Education', 'short_name' => 'Example College', 'code' => 'ECE', 'address' => '12 Example Road',
            'lga' => 'Zaria', 'state' => 'Kaduna', 'email' => 'info@example-college.example', 'phone' => '08030000000',
            'programmes' => $this->programmeCodes()[0] ?? 'DPE', 'allow_extra_users' => 'No',
            'admin_name' => 'Example Admin', 'admin_email' => 'admin@example-college.example',
        ];
    }

    public function intro(): array
    {
        return [
            'An existing college code updates that college. A new code registers the college and creates its first admin login,',
            'emailed with a temporary password that must be changed at first login. "First admin" is only used for new colleges.',
            'Programme codes: separate several with commas, e.g. DPE, DCS. The codes are listed on the "Lists" sheet.',
        ];
    }

    public function lists(): array
    {
        return ['allow_extra_users' => ['Yes', 'No']];
    }

    public function referenceLists(): array
    {
        return ['Programme codes' => $this->programmeCodes()];
    }

    protected function programmeCodes(): array
    {
        return array_keys($this->programmeIds());
    }

    protected function programmeIds(): array
    {
        return $this->programmes ??= Programme::orderBy('code')->pluck('id', 'code')->all();
    }

    public function currentRows(): ?array
    {
        return School::with(['programmes:id,code', 'users' => fn ($q) => $q->orderBy('id')])->orderBy('code')->get()->map(fn ($s) => [
            'name' => $s->name, 'short_name' => $s->short_name, 'code' => $s->code, 'address' => $s->address, 'lga' => $s->lga,
            'state' => $s->state, 'email' => $s->email, 'phone' => $s->phone,
            'programmes' => $s->programmes->pluck('code')->sort()->implode(', '), 'allow_extra_users' => $s->allow_extra_users ? 'Yes' : 'No',
            'admin_name' => $s->users->first()?->name, 'admin_email' => $s->users->first()?->email,
        ])->all();
    }

    public function authorize(): void
    {
        abort_unless($this->user->isKasuAdmin(), 403, 'Only KASU admins can import colleges.');
    }

    protected function validateRow(array $row): array
    {
        $errors = [];
        $code = strtoupper((string) $row['code']);
        $existing = $code !== '' ? School::where('code', $code)->first() : null;
        $ids = [];
        foreach (static::codeList($row['programmes'] ?? null) as $pc) {
            if (! isset($this->programmeIds()[$pc])) {
                $errors[] = 'Programme code '.$pc.' does not exist';
            } else {
                $ids[] = $this->programmeIds()[$pc];
            }
        }
        $extra = static::yesNo($row['allow_extra_users'] ?? null);
        if ($extra === 'invalid') {
            $errors[] = 'Allow extra users must be Yes or No';
        }
        $data = [
            'name' => $row['name'], 'short_name' => $row['short_name'] ?? null, 'code' => $code, 'address' => $row['address'] ?? null,
            'lga' => $row['lga'] ?? null, 'state' => $row['state'] ?? null, 'email' => $row['email'], 'phone' => $row['phone'] ?? null,
            'programme_ids' => $ids, 'allow_extra_users' => $extra === true || ($extra === null && (bool) $existing?->allow_extra_users),
        ];
        // The same rules as the Register school / Edit school form.
        $rules = Accounts::schoolRules($existing);
        if (! $existing) {
            $data['admin_name'] = $row['admin_name'];
            $data['admin_email'] = $row['admin_email'];
            $rules += Accounts::firstAdminRules();
            if ($prev = $this->seenBefore('admin_email', $data['admin_email'], 'row')) {
                $errors[] = 'First admin email is also used on another row of this file';
            }
        }
        $errors = array_merge($errors, $this->check($data, $rules, [
            'admin_email.unique' => 'Email already used by another account',
            'code.unique' => 'College code is already used by another college',
            'programme_ids.*.exists' => 'A programme code does not exist',
        ]));
        $data['_existing'] = $existing;

        return [$data, $errors];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['code'];
    }

    protected function label(array $data, array $raw): string
    {
        return trim(($raw['code'] ?? '').' · '.($raw['name'] ?? ''), ' ·');
    }

    protected function compare(mixed $existing, array $data): array
    {
        $codes = fn ($ids) => Programme::whereIn('id', $ids)->orderBy('code')->pluck('code')->implode(', ');

        return [
            'Name' => [$existing->name, $data['name']], 'Short name' => [$existing->short_name, $data['short_name']],
            'Address' => [$existing->address, $data['address']], 'LGA' => [$existing->lga, $data['lga']], 'State' => [$existing->state, $data['state']],
            'Email' => [$existing->email, $data['email']], 'Phone' => [$existing->phone, $data['phone']],
            'Programmes' => [$existing->programmes()->orderBy('code')->pluck('code')->implode(', '), $codes($data['programme_ids'])],
            'Allow extra users' => [(bool) $existing->allow_extra_users, (bool) $data['allow_extra_users']],
        ];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        if ($existing) {
            $before = $existing->toArray();
            Accounts::updateSchool($existing, $data);
            AuditLog::record('school.updated', 'school', $existing->id, $before, $existing->fresh()->toArray());

            return null;
        }
        [$school, $user, $password] = Accounts::createSchool($data);
        $this->mails[] = [$user, $password, $school];
        AuditLog::record('school.created', 'school', $school->id, null, $school->toArray());

        return ['name' => $user->name, 'email' => $user->email, 'password' => $password, 'for' => $school->name];
    }
}

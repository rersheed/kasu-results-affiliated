<?php

namespace App\Services\Imports;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\School;
use App\Models\User;
use App\Services\SchoolOfficers;

/**
 * School result officers and their course assignments for one session (school admin only).
 * One row per officer and programme. Every row is checked first; if any row has an error,
 * nothing is saved.
 */
class SchoolOfficerImport extends Importer
{
    public static function type(): string
    {
        return 'school-officers';
    }

    public static function contextRules(): array
    {
        return ['session_id' => 'required|integer|exists:academic_sessions,id'];
    }

    public function school(): School
    {
        return $this->user->school;
    }

    public function session(): AcademicSession
    {
        return AcademicSession::findOrFail($this->context['session_id']);
    }

    public function schoolId(): ?int
    {
        return $this->user->school_id;
    }

    public function title(): string
    {
        return 'Result officers';
    }

    public function fileName(): string
    {
        return 'result_officers_'.$this->school()->code.'_'.str_replace('/', '-', $this->session()->name).'.xlsx';
    }

    public function headers(): array
    {
        return [
            'name' => 'Name', 'email' => 'Email', 'phone' => 'Phone', 'active' => 'Active (Yes/No)',
            'programme' => 'Programme code', 'courses' => 'Course codes (comma-separated)',
        ];
    }

    public function requiredColumns(): array
    {
        return ['name', 'email', 'programme', 'courses'];
    }

    public function exampleRow(): array
    {
        return ['name' => 'Example Officer', 'email' => 'officer@example-school.example', 'phone' => '08030000000', 'active' => 'Yes', 'programme' => 'XMP', 'courses' => 'XMP 101, XMP 102'];
    }

    public function intro(): array
    {
        return [
            'College: '.$this->school()->name.'. Session: '.$this->session()->name.'. One row per officer and programme (repeat the officer on another row for a second programme).',
            'A new email creates a result officer login with a temporary password (shown once after saving; it must be changed at first login). The courses listed replace that officer\'s courses in that programme for this session.',
            'Every row is checked first. If any row has an error, nothing is saved.',
        ];
    }

    public function lists(): array
    {
        return [
            'active' => ['Yes', 'No'],
            'programme' => SchoolOfficers::courseOptions($this->school())->pluck('code')->all(),
        ];
    }

    public function referenceLists(): array
    {
        $out = [];
        foreach (SchoolOfficers::courseOptions($this->school()) as $p) {
            $out[$p['code'].' course codes'] = collect($p['courses'])->pluck('code')->all();
        }

        return $out;
    }

    public function currentRows(): ?array
    {
        $codes = $this->school()->programmes()->pluck('code', 'programmes.id');
        $rows = [];
        foreach (SchoolOfficers::of($this->school())->orderBy('name')->get() as $o) {
            foreach (SchoolOfficers::assignments($o, $this->session()->id) as $programmeId => $list) {
                $rows[] = [
                    'name' => $o->name, 'email' => $o->email, 'phone' => $o->phone, 'active' => $o->is_active === false ? 'No' : 'Yes',
                    'programme' => $codes[$programmeId] ?? '', 'courses' => implode(', ', $list),
                ];
            }
        }

        return $rows;
    }

    public function authorize(): void
    {
        abort_unless($this->user->isSchoolAdmin() && $this->user->school_id, 403, 'Only the college admin can manage result officers.');
    }

    /** Adding officers asks for the password again on the single form, so saving the import does too. */
    public function needsPasswordConfirm(): bool
    {
        return true;
    }

    public function allOrNothing(): bool
    {
        return true;
    }

    protected function programmeId(?string $code): ?int
    {
        $code = strtoupper(trim((string) $code));

        return SchoolOfficers::courseOptions($this->school())->firstWhere('code', $code)['id'] ?? null;
    }

    protected function validateRow(array $row): array
    {
        $errors = [];
        $email = $row['email'] !== null ? mb_strtolower($row['email']) : null;
        $existing = $email ? User::where('email', $email)->first() : null;
        if ($existing && (! $existing->isSchoolOfficer() || (int) $existing->school_id !== (int) $this->user->school_id)) {
            $errors[] = 'Email already used by another account';
            $existing = null;
        }
        $active = static::yesNo($row['active'] ?? null);
        if ($active === 'invalid') {
            $errors[] = 'Active must be Yes or No';
        }
        $programmeId = $this->programmeId($row['programme'] ?? null);
        if (($row['programme'] ?? null) !== null && ! $programmeId) {
            $errors[] = 'Programme code '.strtoupper((string) $row['programme']).' is not run by this college';
        }
        $codes = static::codeList($row['courses'] ?? null);
        if (! $codes) {
            $errors[] = 'List at least one course code';
        } elseif ($programmeId) {
            $errors = array_merge($errors, SchoolOfficers::invalidCodes($this->school(), [$programmeId => $codes]));
        }
        // A new email may appear on two rows (two programmes): every row is checked before any is
        // saved, and the first row creates the login.
        $data = ['name' => $row['name'], 'email' => $email, 'phone' => $row['phone'] ?? null, 'is_active' => is_bool($active) ? $active : true, 'programme_id' => $programmeId, 'codes' => $codes];
        // The same rules as the Add officer form.
        $errors = array_merge($errors, $this->check($data, SchoolOfficers::rules($existing), ['email.unique' => 'Email already used by another account']));
        $data['_existing'] = $existing;

        return [$data, array_values(array_unique($errors))];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['email'].'|'.$data['programme_id'];
    }

    protected function label(array $data, array $raw): string
    {
        return trim(($raw['name'] ?? '').' <'.($raw['email'] ?? '').'> · '.strtoupper((string) ($raw['programme'] ?? '')));
    }

    protected function compare(mixed $existing, array $data): array
    {
        $current = SchoolOfficers::assignments($existing, $this->session()->id)[$data['programme_id']] ?? [];
        $sorted = fn ($l) => collect($l)->sort()->implode(', ');

        return [
            'Name' => [$existing->name, $data['name']],
            'Phone' => [$existing->phone, $data['phone']],
            'Active' => [$existing->is_active !== false, $data['is_active']],
            'Courses' => [$sorted($current), $sorted($data['codes'])],
        ];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        $session = $this->session();
        // Look again: an earlier row of this file may have created the login (second programme).
        $officer = User::where('email', $data['email'])->where('role', 'school_officer')->where('school_id', $this->user->school_id)->first();
        $login = null;
        if ($officer) {
            $before = $officer->only(['name', 'phone', 'is_active']);
            SchoolOfficers::update($officer, collect($data)->only(['name', 'phone', 'is_active'])->all());
            [$oldCourses, $newCourses] = SchoolOfficers::syncCourses($officer, $session->id, [$data['programme_id'] => $data['codes']], $this->user, false);
            AuditLog::record('school.officer_updated', 'user', $officer->id, $before + ['courses' => $oldCourses], $officer->only(['name', 'phone', 'is_active']) + ['session' => $session->name, 'courses' => $newCourses, 'via' => 'excel']);
        } else {
            [$officer, $password] = SchoolOfficers::create($this->school(), $data);
            [, $newCourses] = SchoolOfficers::syncCourses($officer, $session->id, [$data['programme_id'] => $data['codes']], $this->user, false);
            AuditLog::record('school.officer_added', 'user', $officer->id, null, $officer->only(['name', 'email', 'role']) + ['session' => $session->name, 'courses' => $newCourses, 'via' => 'excel']);
            $this->mails[] = [$officer, $password, $this->school()];
            $login = ['name' => $officer->name, 'email' => $officer->email, 'password' => $password, 'for' => $this->school()->name.' (result officer)'];
        }

        return $login;
    }
}

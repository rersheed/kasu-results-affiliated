<?php

namespace App\Services\Imports;

use App\Models\AuditLog;
use App\Models\School;
use App\Models\Student;
use App\Services\RegistrationService;

/**
 * Update students' personal details from a filled sheet. Rows are matched by matric number; only changed
 * fields are saved. Matric number, programme and entry session cannot be changed this way.
 */
class StudentUpdateImport extends Importer
{
    protected ?School $school = null;

    public static function type(): string
    {
        return 'students';
    }

    public static function contextRules(): array
    {
        return ['school_id' => 'nullable|integer', 'programme_id' => 'nullable|integer'];
    }

    public function school(): School
    {
        if ($this->school) {
            return $this->school;
        }
        $id = $this->user->isSchool() ? (int) $this->user->school_id : (int) ($this->context['school_id'] ?? 0);
        abort_unless($id, 422, 'Choose a college.');
        abort_unless($this->user->canAccessSchool($id), 403);

        return $this->school = School::findOrFail($id);
    }

    public function schoolId(): ?int
    {
        return $this->school()->id;
    }

    public function title(): string
    {
        return 'Student details';
    }

    public function fileName(): string
    {
        return 'students_'.$this->school()->code.'_details.xlsx';
    }

    public function headers(): array
    {
        return [
            'reg_no' => 'Matric no', 'surname' => 'Surname', 'other_names' => 'Other names', 'sex' => 'Sex (M/F)',
            'dob' => 'Date of birth (YYYY-MM-DD)', 'phone' => 'Phone', 'email' => 'Email', 'state' => 'State', 'lga' => 'LGA',
        ];
    }

    public function headerAliases(): array
    {
        return ['reg_no' => ['Reg no', 'Matric number']];
    }

    public function requiredColumns(): array
    {
        return ['reg_no'];
    }

    public function exampleRow(): array
    {
        return [];
    }

    public function alwaysFilled(): bool
    {
        return true;
    }

    public function intro(): array
    {
        return [
            $this->school()->name.': students\' personal details. Rows are matched by matric number; only the cells you change are saved.',
            'Matric number, programme and entry session cannot be changed here. To register new students use "Upload Excel" on the Students page.',
        ];
    }

    public function lists(): array
    {
        return ['sex' => ['M', 'F']];
    }

    protected function query()
    {
        return Student::where('school_id', $this->school()->id)
            ->when($this->context['programme_id'] ?? null, fn ($q, $p) => $q->where('programme_id', $p))
            ->orderBy('id');
    }

    public function currentRows(): ?array
    {
        return $this->query()->get()->map(fn ($s) => [
            'reg_no' => $s->number, 'surname' => $s->surname, 'other_names' => $s->other_names, 'sex' => $s->sex,
            'dob' => static::ymd($s->dob), 'phone' => $s->phone, 'email' => $s->email, 'state' => $s->state, 'lga' => $s->lga,
        ])->all();
    }

    protected static function ymd($d): ?string
    {
        return $d ? (is_string($d) ? substr($d, 0, 10) : $d->format('Y-m-d')) : null;
    }

    public function authorize(): void
    {
        abort_unless($this->user->isSchoolAdmin() || $this->user->isKasuAdmin(), 403, 'Only college admins and KASU admins can manage students.');
        $this->school();
    }

    protected function validateRow(array $row): array
    {
        $reg = (string) $row['reg_no'];
        $student = $reg !== '' ? Student::where('school_id', $this->school()->id)
            ->where(fn ($q) => $q->where('matric_no', $reg)->orWhere('reg_no', $reg))->first() : null;
        if (! $student) {
            return [['student' => null, '_existing' => null], [$reg === '' ? 'Matric no is required' : 'Matric no '.$reg.' is not a student of this college']];
        }
        $errors = [];
        $data = [];
        // Columns left out of the file keep the stored value.
        foreach (Student::PERSONAL_FIELDS as $f) {
            $data[$f] = array_key_exists($f, $row) ? $row[$f] : ($f === 'dob' ? static::ymd($student->dob) : $student->{$f});
        }
        if ($data['sex'] !== null) {
            $data['sex'] = strtoupper($data['sex']);
        }
        if (array_key_exists('dob', $row)) {
            $dob = static::date($row['dob']);
            if ($dob === 'invalid') {
                $errors[] = 'Date of birth must look like 2004-05-12';
                $dob = null;
            }
            $data['dob'] = $dob;
        }
        // The same rules as the Edit student form, including the duplicate check (name + date of birth).
        $errors = array_merge($errors, $this->check($data, Student::personalRules(), [
            'sex.in' => 'Sex must be M or F', 'dob.required' => 'Date of birth is required (used to catch duplicates)',
        ]));
        if (! $errors && ($dup = RegistrationService::findDuplicate($data['surname'], $data['other_names'], $data['dob'], $student->id))) {
            $errors[] = 'Another student has the same name and date of birth: '.$dup->number;
        }
        if (! $errors && ($prev = $this->seenBefore('person', mb_strtolower($data['surname'].'|'.$data['other_names'].'|'.$data['dob']), $reg))) {
            $errors[] = 'Same name and date of birth as '.$prev.' in this file';
        }
        $data['student'] = $student;
        $data['_existing'] = $student;

        return [$data, $errors];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['student']?->number;
    }

    protected function label(array $data, array $raw): string
    {
        return trim(($raw['reg_no'] ?? '').' · '.trim(($raw['surname'] ?? '').' '.($raw['other_names'] ?? '')), ' ·');
    }

    protected function compare(mixed $existing, array $data): array
    {
        $names = ['surname' => 'Surname', 'other_names' => 'Other names', 'sex' => 'Sex', 'dob' => 'Date of birth', 'phone' => 'Phone', 'email' => 'Email', 'state' => 'State', 'lga' => 'LGA'];
        $out = [];
        foreach ($names as $f => $label) {
            $out[$label] = [$f === 'dob' ? static::ymd($existing->dob) : $existing->{$f}, $data[$f]];
        }

        return $out;
    }

    protected function save(array $data, mixed $existing): ?array
    {
        $changed = [];
        foreach (Student::PERSONAL_FIELDS as $f) {
            $old = $f === 'dob' ? static::ymd($existing->dob) : $existing->{$f};
            if (static::display($old) !== static::display($data[$f])) {
                $changed[$f] = $data[$f];
            }
        }
        if ($changed) {
            $before = $existing->only(array_keys($changed));
            $existing->update($changed);
            AuditLog::record('student.updated', 'student', $existing->id, $before, $changed + ['via' => 'excel']);
        }

        return null;
    }
}

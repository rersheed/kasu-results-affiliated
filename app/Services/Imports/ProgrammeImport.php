<?php

namespace App\Services\Imports;

use App\Models\AuditLog;
use App\Models\Programme;

class ProgrammeImport extends Importer
{
    public static function type(): string
    {
        return 'programmes';
    }

    public function title(): string
    {
        return 'Programmes';
    }

    public function headers(): array
    {
        return ['code' => 'Programme code', 'name' => 'Programme name'];
    }

    public function exampleRow(): array
    {
        return ['code' => 'DXX', 'name' => 'Diploma in Example Studies'];
    }

    public function intro(): array
    {
        return ['An existing programme code updates that programme\'s name; a new code adds a programme.'];
    }

    public function currentRows(): ?array
    {
        return Programme::orderBy('code')->get()->map(fn ($p) => ['code' => $p->code, 'name' => $p->name])->all();
    }

    public function authorize(): void
    {
        abort_unless($this->user->isKasuAdmin(), 403, 'Only KASU admins can import programmes.');
    }

    protected function validateRow(array $row): array
    {
        $data = ['code' => strtoupper((string) $row['code']), 'name' => $row['name']];
        // Same rules as the Add/Edit programme form (the code is the key, so it is not "already taken" here).
        $errors = $this->check($data, ['name' => 'required|string|max:200', 'code' => 'required|alpha_num|max:12']);
        $data['_existing'] = $data['code'] ? Programme::where('code', $data['code'])->first() : null;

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
        return ['Name' => [$existing->name, $data['name']]];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        if ($existing) {
            $before = $existing->only(['name']);
            $existing->update(['name' => $data['name']]);
            AuditLog::record('programme.updated', 'programme', $existing->id, $before, $existing->only(['name']));
        } else {
            $p = Programme::create(['name' => $data['name'], 'code' => $data['code'], 'semesters' => 4]);
            AuditLog::record('programme.created', 'programme', $p->id, null, $p->toArray());
        }

        return null;
    }
}

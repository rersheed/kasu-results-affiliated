<?php

namespace App\Services\Imports;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Services\Grading;

/**
 * The grading bands of one session. The file is the whole scale: the same overlap and coverage checks
 * as the grading screen apply to all rows together, and saving re-grades the session's scores.
 */
class GradingImport extends Importer
{
    protected ?AcademicSession $session = null;

    protected array $notes = [];

    public static function type(): string
    {
        return 'grading';
    }

    public static function contextRules(): array
    {
        return ['session_id' => 'required|integer|exists:academic_sessions,id'];
    }

    public function session(): AcademicSession
    {
        return $this->session ??= AcademicSession::findOrFail($this->context['session_id']);
    }

    public function title(): string
    {
        return 'Grading bands';
    }

    public function fileName(): string
    {
        return 'grading_'.str_replace('/', '-', $this->session()->name).'.xlsx';
    }

    public function headers(): array
    {
        return ['min' => 'Min score', 'max' => 'Max score', 'grade' => 'Grade', 'point' => 'Grade point'];
    }

    public function exampleRow(): array
    {
        return ['min' => '70', 'max' => '100', 'grade' => 'A', 'point' => '5'];
    }

    public function intro(): array
    {
        return [
            'Session: '.$this->session()->name.'. The file is the whole scale: bands must not overlap and must cover every score from 0 to 100.',
            'Saving re-grades every score of this session and recalculates GPA and CGPA.',
        ];
    }

    public function currentRows(): ?array
    {
        return collect(Grading::scaleFor($this->session()->id))->map(fn ($b) => [
            'min' => static::display((float) $b['min']), 'max' => static::display((float) $b['max']), 'grade' => $b['grade'], 'point' => static::display((float) $b['point']),
        ])->all();
    }

    public function authorize(): void
    {
        abort_unless($this->user->isKasuAdmin(), 403, 'Only KASU admins can change the grading scale.');
    }

    /** The example is a real, valid row, so it is never skipped. */
    public function ignoreExampleRow(): bool
    {
        return false;
    }

    public function needsPasswordConfirm(): bool
    {
        return true;
    }

    protected function current(): array
    {
        return collect(Grading::scaleFor($this->session()->id))->keyBy(fn ($b) => strtoupper($b['grade']))->all();
    }

    protected function validateRow(array $row): array
    {
        $data = ['min' => $row['min'], 'max' => $row['max'], 'grade' => $row['grade'] !== null ? strtoupper($row['grade']) : null, 'point' => $row['point']];
        // The rules of one band on the grading screen.
        $errors = $this->check(['bands' => [$data]], [
            'bands.*.min' => 'required|numeric|min:0|max:100',
            'bands.*.max' => 'required|numeric|min:0|max:100|gte:bands.*.min',
            'bands.*.grade' => 'required|string|max:3',
            'bands.*.point' => 'required|numeric|min:0|max:10',
        ], [
            'bands.*.max.gte' => 'Max score must not be below the min score',
        ], ['bands.0.min' => 'Min score', 'bands.0.max' => 'Max score', 'bands.0.grade' => 'Grade', 'bands.0.point' => 'Grade point']);
        $data['_existing'] = $data['grade'] ? ($this->current()[$data['grade']] ?? null) : null;

        return [$data, $errors];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['grade'];
    }

    protected function label(array $data, array $raw): string
    {
        return 'Grade '.($raw['grade'] ?? '?').' ('.($raw['min'] ?? '?').'–'.($raw['max'] ?? '?').')';
    }

    protected function compare(mixed $existing, array $data): array
    {
        return [
            'Min score' => [(float) $existing['min'], (float) $data['min']],
            'Max score' => [(float) $existing['max'], (float) $data['max']],
            'Grade point' => [(float) $existing['point'], (float) $data['point']],
        ];
    }

    /** The bands are checked together; if they overlap or leave scores uncovered, nothing can be saved. */
    protected function finalize(array &$rows): array
    {
        $valid = collect($rows)->where('action', '!=', 'error');
        $bands = $valid->map(fn ($r) => $r['data'])->values()->all();
        $error = collect($rows)->contains('action', 'error')
            ? 'Fix the rows with errors: the grading scale is saved as a whole'
            : Grading::checkBands($bands);
        if ($error) {
            foreach ($rows as &$r) {
                if ($r['action'] !== 'error') {
                    $r['action'] = 'error';
                    $r['message'] = $error;
                }
            }

            return ['scale_error' => $error];
        }
        $inFile = collect($bands)->pluck('grade')->flip();
        $removed = collect($this->current())->keys()->reject(fn ($g) => isset($inFile[$g]))->values()->all();

        return ['removed_grades' => $removed];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        return null; // the whole scale is saved in afterSave()
    }

    protected function afterSave(array $rows, array $extras): array
    {
        $changed = collect($rows)->whereIn('action', ['create', 'update'])->isNotEmpty() || ! empty($extras['removed_grades']);
        if (! $changed || ! empty($extras['scale_error'])) {
            return [];
        }
        $bands = collect($rows)->where('action', '!=', 'error')->map(fn ($r) => $r['data'])->values()->all();
        $before = Grading::scaleFor($this->session()->id);
        $n = Grading::saveScale($this->session(), $bands);
        AuditLog::record('grading.updated', 'session', $this->session()->id, $before, collect($bands)->sortByDesc('min')->values()->all() + ['via' => 'excel']);

        return ['Grading scale saved for '.$this->session()->name.'. '.$n.' students recalculated.'];
    }
}

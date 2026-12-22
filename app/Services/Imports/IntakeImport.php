<?php

namespace App\Services\Imports;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Curriculum;
use App\Models\CurriculumIntake;
use App\Models\Programme;
use App\Services\CurriculumEditor;

class IntakeImport extends Importer
{
    public static function type(): string
    {
        return 'intakes';
    }

    public function title(): string
    {
        return 'Intake mapping';
    }

    public function headers(): array
    {
        return ['programme' => 'Programme code', 'session' => 'Intake session', 'curriculum' => 'Curriculum name'];
    }

    public function exampleRow(): array
    {
        $p = Programme::orderBy('code')->first();
        $c = $p ? Curriculum::where('programme_id', $p->id)->where('status', 'active')->orderByDesc('id')->first() : null;

        return ['programme' => $p?->code ?? 'DPE', 'session' => AcademicSession::orderByDesc('start_year')->value('name') ?? '2026/2027', 'curriculum' => $c?->name ?? 'DPE 2025 Curriculum'];
    }

    public function intro(): array
    {
        return ['Which curriculum each intake (the class that entered in a session) follows. Only active curricula can be mapped.'];
    }

    public function lists(): array
    {
        return [
            'programme' => Programme::orderBy('code')->pluck('code')->all(),
            'session' => AcademicSession::orderByDesc('start_year')->pluck('name')->all(),
            'curriculum' => Curriculum::where('status', 'active')->orderBy('name')->pluck('name')->unique()->values()->all(),
        ];
    }

    public function currentRows(): ?array
    {
        return CurriculumIntake::with(['programme:id,code', 'entrySession:id,name,start_year', 'curriculum:id,name'])->get()
            ->sortBy(fn ($m) => [$m->programme->code, $m->entrySession->start_year])
            ->map(fn ($m) => ['programme' => $m->programme->code, 'session' => $m->entrySession->name, 'curriculum' => $m->curriculum->name])->values()->all();
    }

    public function authorize(): void
    {
        abort_unless($this->user->canManageCurriculum(), 403, 'Only KASU admins and curriculum managers can map intakes.');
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

    protected function validateRow(array $row): array
    {
        $errors = [];
        $programme = $row['programme'] ? Programme::where('code', strtoupper($row['programme']))->first() : null;
        $session = $row['session'] ? AcademicSession::where('name', $row['session'])->first() : null;
        if (! $row['programme']) {
            $errors[] = 'Programme code is required';
        } elseif (! $programme) {
            $errors[] = 'Programme code '.strtoupper($row['programme']).' does not exist';
        }
        if (! $row['session']) {
            $errors[] = 'Intake session is required';
        } elseif (! $session) {
            $errors[] = 'Session '.$row['session'].' does not exist';
        }
        $cur = null;
        if (! $row['curriculum']) {
            $errors[] = 'Curriculum name is required';
        } elseif ($programme) {
            $cur = Curriculum::where('programme_id', $programme->id)->where('name', $row['curriculum'])->first();
            if (! $cur) {
                $errors[] = 'Curriculum "'.$row['curriculum'].'" does not exist for '.$programme->code;
            }
        }
        $existing = ($programme && $session) ? CurriculumIntake::where(['programme_id' => $programme->id, 'entry_session_id' => $session->id])->first() : null;
        if (! $errors && ($blocked = CurriculumEditor::mapBlocked($programme, $cur, $existing?->curriculum_id))) {
            $errors[] = $blocked;
        }

        return [['programme' => $programme, 'session' => $session, 'curriculum' => $cur, '_existing' => $existing], $errors];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['programme']->id.'|'.$data['session']->id;
    }

    protected function label(array $data, array $raw): string
    {
        return trim(($raw['programme'] ?? '').' '.($raw['session'] ?? '').' intake');
    }

    protected function compare(mixed $existing, array $data): array
    {
        return ['Curriculum' => [$existing->curriculum?->name, $data['curriculum']->name]];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        $res = CurriculumEditor::mapIntake($data['programme'], $data['session'], $data['curriculum']);
        if (! $res['error']) {
            AuditLog::record($res['action'], 'programme', $data['programme']->id, $res['before'], $res['after'] + ['via' => 'excel']);
        }

        return null;
    }
}

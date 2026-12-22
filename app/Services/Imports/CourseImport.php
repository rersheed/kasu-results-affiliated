<?php

namespace App\Services\Imports;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Curriculum;
use App\Services\CurriculumEditor;

/**
 * The courses of one curriculum (all four semesters). Same rules as the curriculum edit page:
 * a course with registrations keeps its code, level, semester and type; credit-unit changes recalculate
 * results; a course in use is never removed.
 */
class CourseImport extends Importer
{
    protected ?Curriculum $curriculum = null;

    public static function type(): string
    {
        return 'courses';
    }

    public static function contextRules(): array
    {
        return ['curriculum_id' => 'required|integer|exists:curricula,id', 'remove_missing' => 'nullable|boolean'];
    }

    public function curriculum(): Curriculum
    {
        return $this->curriculum ??= Curriculum::with('programme')->findOrFail($this->context['curriculum_id']);
    }

    public function title(): string
    {
        return 'Courses';
    }

    public function fileName(): string
    {
        return 'courses_'.preg_replace('/[^A-Za-z0-9]+/', '_', $this->curriculum()->name).'.xlsx';
    }

    public function headers(): array
    {
        return [
            'code' => 'Course code', 'title' => 'Course title', 'credit_units' => 'Credit units',
            'level' => 'Level (1/2)', 'semester' => 'Semester (1/2)', 'type' => 'Type (core/elective)',
        ];
    }

    public function exampleRow(): array
    {
        return ['code' => 'XMP 101', 'title' => 'Example course (replace this row)', 'credit_units' => '2', 'level' => '1', 'semester' => '1', 'type' => 'core'];
    }

    public function intro(): array
    {
        $c = $this->curriculum();

        return [
            'Curriculum: '.$c->name.' ('.$c->programme->code.', '.$c->status.'). Level 1 = Diploma 1, Level 2 = Diploma 2.',
            'An existing course code in this curriculum updates that course. If students are registered for it, only its title and credit units can change.',
        ];
    }

    public function lists(): array
    {
        return ['level' => ['1', '2'], 'semester' => ['1', '2'], 'type' => ['core', 'elective']];
    }

    public function currentRows(): ?array
    {
        return $this->curriculum()->courses()->orderBy('level')->orderBy('semester')->orderBy('type')->orderBy('code')->get()
            ->map(fn ($c) => ['code' => $c->code, 'title' => $c->title, 'credit_units' => (string) $c->credit_units, 'level' => (string) $c->level, 'semester' => (string) $c->semester, 'type' => $c->type])->all();
    }

    public function authorize(): void
    {
        abort_unless($this->user->canManageCurriculum(), 403, 'Only KASU admins and curriculum managers can change curricula.');
    }

    public function needsPasswordConfirm(): bool
    {
        return true;
    }

    protected function validateRow(array $row): array
    {
        $cur = $this->curriculum();
        $code = CurriculumEditor::normaliseCode((string) $row['code']);
        $existing = $code !== '' ? Course::where(['curriculum_id' => $cur->id, 'code' => $code])->first() : null;
        $data = [
            'code' => $code, 'title' => $row['title'], 'credit_units' => $row['credit_units'],
            'level' => $row['level'], 'semester' => $row['semester'], 'type' => $row['type'] !== null ? mb_strtolower($row['type']) : null,
        ];
        $errors = [];
        if ($lock = $cur->lockReason()) {
            $errors[] = $lock;
        }
        $rules = CurriculumEditor::courseRules($cur, $existing);
        unset($rules['register_existing']);
        $errors = array_merge($errors, $this->check($data, $rules, [
            'level.in' => 'Level must be 1 or 2', 'semester.in' => 'Semester must be 1 or 2', 'type.in' => 'Type must be core or elective',
            'credit_units.integer' => 'Credit units must be a whole number from 1 to 12',
        ]));
        if (! $errors && $existing && ($blocked = CurriculumEditor::updateBlocked($existing, $data))) {
            $errors[] = $blocked[1];
        }
        $data['_existing'] = $existing;

        return [$data, $errors];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['code'];
    }

    protected function label(array $data, array $raw): string
    {
        return trim(($data['code'] ?? '').' · '.($raw['title'] ?? ''), ' ·');
    }

    protected function compare(mixed $existing, array $data): array
    {
        return [
            'Title' => [$existing->title, $data['title']], 'Credit units' => [$existing->credit_units, $data['credit_units']],
            'Level' => [$existing->level, $data['level']], 'Semester' => [$existing->semester, $data['semester']], 'Type' => [$existing->type, $data['type']],
        ];
    }

    protected function warnings(array $data, mixed $existing): array
    {
        if ($existing && (int) $existing->credit_units !== (int) $data['credit_units']) {
            $n = CourseRegistration::where('course_id', $existing->id)->distinct()->count('student_id');
            if ($n) {
                return ['GPA and CGPA will be recalculated for '.$n.' student'.($n === 1 ? '' : 's')];
            }
        }

        return [];
    }

    /** With "Remove courses not in this file": list what would be removed, and refuse courses in use. */
    protected function finalize(array &$rows): array
    {
        if (empty($this->context['remove_missing'])) {
            return [];
        }
        $inFile = collect($rows)->map(fn ($r) => CurriculumEditor::normaliseCode((string) ($r['raw']['code'] ?? '')))->filter()->flip();
        $removals = $this->curriculum()->courses()->withCount('registrations')->orderBy('code')->get()
            ->reject(fn ($c) => isset($inFile[$c->code]))
            ->map(fn ($c) => [
                'id' => $c->id, 'code' => $c->code, 'title' => $c->title,
                'blocked' => $c->registrations_count ? 'Students are registered for it, so it stays' : null,
            ])->values()->all();

        return ['removals' => $removals];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        $cur = $this->curriculum();
        if ($existing) {
            $before = $existing->toArray();
            $recalc = CurriculumEditor::updateCourse($existing, $data);
            AuditLog::record('course.updated', 'course', $existing->id, $before, $existing->fresh()->toArray() + ['curriculum' => $cur->name, 'students_recalculated' => $recalc, 'via' => 'excel']);
        } else {
            [$c] = CurriculumEditor::addCourse($cur, $data);
            AuditLog::record('course.created', 'course', $c->id, null, $c->toArray() + ['curriculum' => $cur->name, 'via' => 'excel']);
        }

        return null;
    }

    protected function afterSave(array $rows, array $extras): array
    {
        $removed = 0;
        foreach ($extras['removals'] ?? [] as $r) {
            if ($r['blocked']) {
                continue;
            }
            $course = Course::find($r['id']);
            if (! $course || CurriculumEditor::removeBlocked($course, $this->curriculum())) {
                continue;
            }
            AuditLog::record('course.deleted', 'course', $course->id, $course->toArray() + ['curriculum' => $this->curriculum()->name, 'via' => 'excel'], null);
            $course->delete();
            $removed++;
        }

        return $removed ? [$removed.' course'.($removed === 1 ? '' : 's').' removed from '.$this->curriculum()->name.'.'] : [];
    }
}

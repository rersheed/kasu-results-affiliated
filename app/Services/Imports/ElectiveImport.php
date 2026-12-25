<?php

namespace App\Services\Imports;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Curriculum;
use App\Models\Student;
use App\Services\RegistrationService;
use App\Support\Scope;
use Illuminate\Support\Collection;

/**
 * Elective choices for one class (school, programme, session, level, semester): reg no, then one
 * Yes/No column per elective. Same rules as the electives screen: electives offered are those of each
 * student's curriculum, an elective with scores stays registered, unit limits give warnings.
 */
class ElectiveImport extends Importer
{
    protected ?Scope $scope = null;

    protected ?array $setup = null;

    public static function type(): string
    {
        return 'electives';
    }

    public static function contextRules(): array
    {
        return [
            'school_id' => 'nullable|integer', 'programme_id' => 'required|integer', 'session_id' => 'required|integer',
            'level' => 'required|in:1,2', 'semester' => 'required|in:1,2',
        ];
    }

    public function scope(): Scope
    {
        return $this->scope ??= Scope::fromArray($this->user, $this->context);
    }

    public function schoolId(): ?int
    {
        return $this->scope()->school->id;
    }

    public function title(): string
    {
        return 'Electives';
    }

    public function fileName(): string
    {
        return 'electives_'.$this->scope()->fileStem().'.xlsx';
    }

    /** Students of the class, their curricula and the electives each curriculum offers (by code). */
    protected function setup(): array
    {
        if ($this->setup) {
            return $this->setup;
        }
        $sc = $this->scope();
        $students = $sc->studentsQuery()->get();
        $curricula = Curriculum::with('electiveRules')->whereIn('id', $students->pluck('curriculum_id')->filter()->unique())->get()->keyBy('id');
        $offered = Course::whereIn('curriculum_id', $curricula->keys())->where('level', $sc->level)->where('semester', $sc->semester)
            ->where('type', 'elective')->orderBy('code')->get();
        $regs = CourseRegistration::where('academic_session_id', $sc->session->id)->whereIn('course_id', $offered->pluck('id'))
            ->whereIn('student_id', $students->pluck('id'))->with('score')->get()->groupBy('student_id');

        return $this->setup = [
            'students' => $students->flatMap(fn ($s) => collect(Student::numberKeys($s))->mapWithKeys(fn ($k) => [$k => $s])),
            'curricula' => $curricula,
            'byCurriculum' => $offered->groupBy('curriculum_id')->map(fn ($g) => $g->keyBy('code')),
            'codes' => $offered->pluck('code')->unique()->sort()->values()->all(),
            'regs' => $regs,
        ];
    }

    public function headers(): array
    {
        $h = ['reg_no' => 'Matric no', 'name' => 'Name'];
        foreach ($this->setup()['codes'] as $code) {
            $h['e:'.$code] = $code;
        }

        return $h;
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
        $sc = $this->scope();
        $lines = [$sc->school->name.' | '.$sc->programme->code.' | '.$sc->levelLabel().' | '.$sc->session->name.' | Semester '.$sc->semester];
        foreach ($this->setup()['curricula'] as $c) {
            $rule = $c->ruleFor($sc->level, $sc->semester);
            $lines[] = $c->name.': electives '.collect($this->setup()['byCurriculum'][$c->id] ?? [])->map(fn ($x) => $x->code.' ('.$x->credit_units.' units)')->implode(', ')
                .($rule ? '; allowed elective units '.$rule->min_units.'–'.($rule->max_units ?? 'any') : '');
        }
        $lines[] = 'Type Yes for each elective a student takes and No for the others. N/A means the elective is not in that student\'s curriculum.';

        return $lines;
    }

    public function lists(): array
    {
        $l = [];
        foreach ($this->setup()['codes'] as $code) {
            $l['e:'.$code] = ['Yes', 'No', 'N/A'];
        }

        return $l;
    }

    public function currentRows(): ?array
    {
        $s = $this->setup();

        return $s['students']->unique('id')->values()->map(function ($st) use ($s) {
            $row = ['reg_no' => $st->number, 'name' => $st->full_name];
            $mine = $s['byCurriculum'][$st->curriculum_id] ?? collect();
            $have = ($s['regs'][$st->id] ?? collect())->pluck('course_id')->flip();
            foreach ($s['codes'] as $code) {
                $c = $mine[$code] ?? null;
                $row['e:'.$code] = ! $c ? 'N/A' : (isset($have[$c->id]) ? 'Yes' : 'No');
            }

            return $row;
        })->all();
    }

    public function authorize(): void
    {
        abort_unless($this->user->isSchoolAdmin() || $this->user->isKasuAdmin(), 403, 'Only college admins and KASU admins can manage electives.');
        $this->scope(); // checks access to the school
    }

    protected function validateRow(array $row): array
    {
        $s = $this->setup();
        $reg = mb_strtoupper((string) $row['reg_no']);
        $student = $s['students'][$reg] ?? null;
        if (! $student) {
            return [['student' => null, '_existing' => null], [$reg === '' ? 'Matric no is required' : 'Matric no '.$reg.' is not in this class']];
        }
        $errors = [];
        $mine = $s['byCurriculum'][$student->curriculum_id] ?? collect();
        $curName = $s['curricula']->get($student->curriculum_id)?->name ?? 'their curriculum';
        $want = [];
        foreach ($s['codes'] as $code) {
            $v = $row['e:'.$code] ?? null;
            if ($v !== null && strcasecmp($v, 'N/A') === 0) {
                $v = null;
                $na = true;
            } else {
                $na = false;
            }
            $yes = static::yesNo($v);
            if ($yes === 'invalid') {
                $errors[] = $code.' must be Yes or No';

                continue;
            }
            if ($yes === true) {
                if (! isset($mine[$code])) {
                    $errors[] = $code.' is not offered in '.$curName;

                    continue;
                }
                $want[] = $mine[$code]->id;
            }
        }
        $have = $s['regs'][$student->id] ?? collect();

        return [['student' => $student, 'want' => $want, 'curriculum_id' => $student->curriculum_id, '_existing' => $have->isEmpty() && ! $want ? null : $have], $errors];
    }

    protected function uniqueKey(array $data): ?string
    {
        return $data['student']?->number;
    }

    protected function label(array $data, array $raw): string
    {
        return trim(($raw['reg_no'] ?? '').' · '.($data['student']?->full_name ?? $raw['name'] ?? ''), ' ·');
    }

    /** The registrations the student will have after saving: chosen ones plus electives that already have scores. */
    protected function result(array $data, Collection $have): array
    {
        $kept = $have->filter(fn ($r) => $r->score && ! in_array($r->course_id, $data['want'], true))->pluck('course_id')->all();

        return array_values(array_unique(array_merge($data['want'], $kept)));
    }

    protected function compare(mixed $existing, array $data): array
    {
        $existing = $existing ?? collect();
        $after = $this->result($data, $existing);
        $before = $existing->pluck('course_id')->all();
        $codes = Course::whereIn('id', array_merge($after, $before))->pluck('code', 'id');
        $diff = [];
        foreach ($codes as $id => $code) {
            $diff[$code] = [in_array($id, $before) ? 'Yes' : 'No', in_array($id, $after) ? 'Yes' : 'No'];
        }

        return $diff;
    }

    protected function warnings(array $data, mixed $existing): array
    {
        $w = [];
        $existing = $existing ?? collect();
        foreach ($existing as $r) {
            if ($r->score && ! in_array($r->course_id, $data['want'], true)) {
                $w[] = Course::find($r->course_id)?->code.' already has scores, so it stays registered';
            }
        }
        $cur = $this->setup()['curricula'][$data['curriculum_id']] ?? null;
        $rule = $cur?->ruleFor($this->scope()->level, $this->scope()->semester);
        if ($rule) {
            $units = Course::whereIn('id', $this->result($data, $existing))->sum('credit_units');
            if ($units < $rule->min_units || ($rule->max_units && $units > $rule->max_units)) {
                $w[] = 'Electives total '.$units.' units; '.$cur->name.' allows '.$rule->min_units.'–'.($rule->max_units ?? 'any');
            }
        }

        return $w;
    }

    protected function evaluate(array $raw): array
    {
        [$rows, $extras] = parent::evaluate($raw);
        // A student with no electives before and none chosen is "no change", not a new record.
        foreach ($rows as &$r) {
            if ($r['action'] === 'create') {
                $r['changes'] = $this->changeList($this->compare(collect(), $r['data']));
                $r['action'] = $r['changes'] ? 'update' : 'skip';
                $r['message'] = $r['changes'] ? null : 'No change';
            }
        }

        return [$rows, $extras];
    }

    protected function save(array $data, mixed $existing): ?array
    {
        RegistrationService::saveElectives($this->scope(), [['student_id' => $data['student']->id, 'course_ids' => $data['want']]]);

        return null;
    }

    protected function afterSave(array $rows, array $extras): array
    {
        $changed = collect($rows)->where('action', 'update');
        if ($changed->isNotEmpty()) {
            AuditLog::record('electives.saved', 'batch', $this->scope()->batch()->id, null, $changed->map(fn ($r) => ['student_id' => $r['data']['student']->id, 'course_ids' => $r['data']['want']])->values()->all() + ['via' => 'excel']);
        }

        return [];
    }
}

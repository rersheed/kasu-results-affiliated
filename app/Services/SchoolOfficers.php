<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\School;
use App\Models\SchoolOfficerCourse;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * School result officers: added by the school admin (no KASU approval), each assigned the courses
 * they may enter scores for, per session. The "Result officers" page and its Excel import both go
 * through here, so they use the same rules.
 */
class SchoolOfficers
{
    public static function rules(?User $officer = null): array
    {
        return [
            'name' => 'required|string|max:150',
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($officer?->id)],
            'phone' => 'nullable|string|max:30',
        ];
    }

    /** @return array{0: User, 1: string} the officer and the temporary password */
    public static function create(School $school, array $data): array
    {
        $password = Accounts::temporaryPassword();
        $user = User::create([
            'name' => $data['name'], 'email' => mb_strtolower($data['email']), 'phone' => $data['phone'] ?? null,
            'password' => $password, 'role' => 'school_officer', 'school_id' => $school->id,
            'must_change_password' => true, 'is_active' => $data['is_active'] ?? true,
        ]);

        return [$user, $password];
    }

    public static function update(User $officer, array $data): void
    {
        $officer->update(collect($data)->only(['name', 'email', 'phone', 'is_active'])->all());
        if (! $officer->is_active) {
            $officer->deleteSessions();
        }
    }

    /** Officers of a school. */
    public static function of(School $school)
    {
        return User::where('school_id', $school->id)->where('role', 'school_officer');
    }

    /**
     * The courses a school can assign, per programme it runs: every course code in the programme's
     * curricula (the latest curriculum's title wins), with level and semester.
     *
     * @return Collection<int, array{id:int, code:string, name:string, courses: array}>
     */
    public static function courseOptions(School $school): Collection
    {
        return $school->programmes()->orderBy('code')->get(['programmes.id', 'programmes.code', 'programmes.name'])->map(function ($p) {
            $courses = Course::whereHas('curriculum', fn ($q) => $q->where('programme_id', $p->id)->where('status', '!=', 'retired'))
                ->orderByDesc('curriculum_id')->get(['code', 'title', 'level', 'semester', 'type', 'credit_units'])
                ->unique(fn ($c) => CurriculumEditor::normaliseCode($c->code))
                ->sortBy(fn ($c) => [$c->level, $c->semester, $c->code])
                ->map(fn ($c) => ['code' => CurriculumEditor::normaliseCode($c->code), 'title' => $c->title, 'level' => $c->level, 'semester' => $c->semester, 'type' => $c->type])
                ->values()->all();

            return ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'courses' => $courses];
        })->values();
    }

    /** The course codes an officer is assigned for a session: programme_id => [codes]. */
    public static function assignments(User $officer, int $sessionId): array
    {
        return SchoolOfficerCourse::where('user_id', $officer->id)->where('academic_session_id', $sessionId)
            ->orderBy('course_code')->get()->groupBy('programme_id')
            ->map(fn ($g) => $g->pluck('course_code')->values()->all())->all();
    }

    /**
     * Replace an officer's courses for a session. $byProgramme: programme_id => [codes]; only the
     * programmes given are replaced, unless $all is true (then every other programme is cleared).
     * Returns [before, after] for the audit log.
     */
    public static function syncCourses(User $officer, int $sessionId, array $byProgramme, ?User $actor, bool $all = true): array
    {
        $before = static::assignments($officer, $sessionId);
        $q = SchoolOfficerCourse::where('user_id', $officer->id)->where('academic_session_id', $sessionId);
        if (! $all) {
            $q->whereIn('programme_id', array_keys($byProgramme));
        }
        $q->delete();
        foreach ($byProgramme as $programmeId => $codes) {
            foreach (collect($codes)->map(fn ($c) => CurriculumEditor::normaliseCode((string) $c))->filter()->unique() as $code) {
                SchoolOfficerCourse::create([
                    'user_id' => $officer->id, 'school_id' => $officer->school_id, 'academic_session_id' => $sessionId,
                    'programme_id' => (int) $programmeId, 'course_code' => $code, 'created_by' => $actor?->id,
                ]);
            }
        }
        $officer->unsetRelation('officerCourses');

        return [$before, static::assignments($officer, $sessionId)];
    }

    /** Check codes against the school's course options. Returns plain-language errors. */
    public static function invalidCodes(School $school, array $byProgramme): array
    {
        $options = static::courseOptions($school)->keyBy('id');
        $errors = [];
        foreach ($byProgramme as $programmeId => $codes) {
            $p = $options[(int) $programmeId] ?? null;
            if (! $p) {
                $errors[] = 'This college does not run that programme.';

                continue;
            }
            $known = collect($p['courses'])->pluck('code')->all();
            foreach ($codes as $code) {
                $code = CurriculumEditor::normaliseCode((string) $code);
                if ($code !== '' && ! in_array($code, $known, true)) {
                    $errors[] = 'Course code '.$code.' is not in any '.$p['code'].' curriculum';
                }
            }
        }

        return $errors;
    }

    /**
     * Copy every officer's assignments from the previous session into this one (officers that
     * already have courses for this session are left alone). Returns the number of courses copied.
     */
    public static function copyFromPrevious(School $school, AcademicSession $session, ?User $actor): int
    {
        $prev = $session->previous();
        if (! $prev) {
            return 0;
        }
        $n = 0;
        foreach (static::of($school)->get() as $officer) {
            if (SchoolOfficerCourse::where('user_id', $officer->id)->where('academic_session_id', $session->id)->exists()) {
                continue;
            }
            $old = static::assignments($officer, $prev->id);
            if (! $old) {
                continue;
            }
            static::syncCourses($officer, $session->id, $old, $actor);
            $n += collect($old)->flatten()->count();
        }
        if ($n) {
            AuditLog::record('school.officers_copied', 'school', $school->id, null, ['from' => $prev->name, 'to' => $session->name, 'courses' => $n]);
        }

        return $n;
    }
}

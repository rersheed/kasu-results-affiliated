<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CourseRegistration;
use App\Models\Score;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ScoreService
{
    public static function mode(): string
    {
        return Setting::get('score_mode', 'split');
    }

    /**
     * Validate one row of input. Returns [normalised values, error|null].
     * Input keys: ca, exam, total, code. Blank everything = clear the score.
     */
    public static function normalise(array $in): array
    {
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        $blank = fn ($v) => $v === null || $v === '';
        if ($code !== '') {
            if (! array_key_exists($code, Grading::codes())) {
                return [null, "Unknown code \"$code\""];
            }

            return [['ca' => null, 'exam' => null, 'total' => null, 'special_code' => $code], null];
        }
        $caMax = (float) Setting::get('ca_max', 40);
        $exMax = (float) Setting::get('exam_max', 60);
        if (static::mode() === 'split' && (! $blank($in['ca'] ?? null) || ! $blank($in['exam'] ?? null))) {
            $ca = $in['ca'] ?? null; $exam = $in['exam'] ?? null;
            foreach (['CA' => [$ca, $caMax], 'Exam' => [$exam, $exMax]] as $label => [$v, $max]) {
                if (! $blank($v) && (! is_numeric($v) || $v < 0 || $v > $max)) {
                    return [null, "$label must be a number from 0 to $max"];
                }
            }
            $ca = $blank($ca) ? null : round((float) $ca, 2);
            $exam = $blank($exam) ? null : round((float) $exam, 2);
            $total = ($ca === null && $exam === null) ? null : round(($ca ?? 0) + ($exam ?? 0), 2);

            return [['ca' => $ca, 'exam' => $exam, 'total' => $total, 'special_code' => null], null];
        }
        $t = $in['total'] ?? null;
        if ($blank($t)) {
            return [['ca' => null, 'exam' => null, 'total' => null, 'special_code' => null], null];
        }
        if (! is_numeric($t) || $t < 0 || $t > 100) {
            return [null, 'Score must be a number from 0 to 100'];
        }

        return [['ca' => null, 'exam' => null, 'total' => round((float) $t, 2), 'special_code' => null], null];
    }

    /** Save a score (already permission-checked). Records the old and new value. Does not recalculate. */
    public static function save(CourseRegistration $reg, array $values, User $user, string $via = 'grid'): ?Score
    {
        $score = $reg->score;
        $before = $score ? $score->only(['ca', 'exam', 'total', 'special_code']) : null;
        $empty = $values['total'] === null && $values['special_code'] === null && $values['ca'] === null && $values['exam'] === null;
        if ($empty) {
            if ($score) {
                $score->delete();
                AuditLog::record('score.cleared', 'score', $score->id, $before, null, $via);
            }
            $reg->unsetRelation('score');

            return null;
        }
        $grade = null; $point = null;
        if ($values['special_code']) {
            $grade = $values['special_code'];
            $point = 0;
        } elseif ($values['total'] !== null) {
            [$grade, $point] = Grading::grade($values['total'], $reg->academic_session_id) ?? [null, null];
        }
        $data = array_merge($values, ['grade' => $grade, 'grade_point' => $point, 'updated_by' => $user->id]);
        $after = array_intersect_key($values, array_flip(['ca', 'exam', 'total', 'special_code']));
        if ($score) {
            if ($before == $after) {
                return $score;
            }
            $score->update($data);
        } else {
            $score = Score::create(array_merge($data, ['course_registration_id' => $reg->id, 'entered_by' => $user->id]));
        }
        AuditLog::record($before ? 'score.updated' : 'score.created', 'score', $score->id, $before, $after, $via);
        $reg->setRelation('score', $score);

        return $score;
    }

    public static function assertEditable(User $user, CourseRegistration $reg): void
    {
        $batch = static::batchFor($reg);
        if ($reason = SemesterPlanner::editBlockReason($user, $batch)) {
            throw ValidationException::withMessages(['scores' => $reason]);
        }
        if (! $user->canEnterCourse($reg->student->school_id, $reg->course_id, $reg->academic_session_id)) {
            throw ValidationException::withMessages(['scores' => 'This course is not assigned to you.']);
        }
    }

    public static function batchFor(CourseRegistration $reg)
    {
        $reg->loadMissing('student');
        $level = \App\Models\Enrollment::where('student_id', $reg->student_id)->where('academic_session_id', $reg->academic_session_id)->value('level')
            ?? $reg->course->level;

        return SemesterPlanner::batch($reg->student->school_id, $reg->student->programme_id, $reg->academic_session_id, $level, $reg->semester);
    }
}

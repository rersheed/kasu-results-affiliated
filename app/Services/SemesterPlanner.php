<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\CourseRegistration;
use App\Models\ResultBatch;
use App\Models\ResultEntryPermission;
use App\Models\SemesterWindow;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The semester window rule: schools enter semesters 1-3 of every class, KASU enters semester 4.
 * A class that entered in session E takes semester 1 and 2 in E (Diploma 1) and semester 3 and 4 in E+1 (Diploma 2).
 */
class SemesterPlanner
{
    public static function semesterNo(int $level, int $semester): int
    {
        return ($level - 1) * 2 + $semester;
    }

    public static function label(int $level, int $semester): string
    {
        return 'Diploma '.$level.', '.($semester == 1 ? 'First' : 'Second').' Semester';
    }

    /** The four semesters of a class that entered in the given session. */
    public static function planFor(AcademicSession $entry): array
    {
        $next = AcademicSession::nameFor($entry->start_year + 1);

        return [
            ['order' => 1, 'session' => $entry->name, 'level' => 1, 'semester' => 1, 'by' => 'College'],
            ['order' => 2, 'session' => $entry->name, 'level' => 1, 'semester' => 2, 'by' => 'College'],
            ['order' => 3, 'session' => $next, 'level' => 2, 'semester' => 1, 'by' => 'College'],
            ['order' => 4, 'session' => $next, 'level' => 2, 'semester' => 2, 'by' => 'KASU admin'],
        ];
    }

    public static function batch(int $schoolId, int $programmeId, int $sessionId, int $level, int $semester): ResultBatch
    {
        return ResultBatch::firstOrCreate([
            'school_id' => $schoolId, 'programme_id' => $programmeId,
            'academic_session_id' => $sessionId, 'level' => $level, 'semester' => $semester,
        ], ['status' => 'draft']);
    }

    public static function previousBatchKey(ResultBatch $b): ?array
    {
        if ($b->semester == 2) {
            return [$b->academic_session_id, $b->level, 1];
        }
        if ($b->level == 2) {
            $prev = AcademicSession::find($b->academic_session_id)?->previous();

            return $prev ? [$prev->id, 1, 2] : null;
        }

        return null;
    }

    /** Has the semester before this one been submitted (or does it have nothing to submit)? */
    public static function previousDone(ResultBatch $b): bool
    {
        $key = static::previousBatchKey($b);
        if (! $key) {
            return true;
        }
        [$sessionId, $level, $semester] = $key;
        $hasRegs = CourseRegistration::where('academic_session_id', $sessionId)->where('semester', $semester)
            ->whereHas('student', fn ($q) => $q->where('school_id', $b->school_id)->where('programme_id', $b->programme_id))
            ->whereHas('student.enrollments', fn ($q) => $q->where('academic_session_id', $sessionId)->where('level', $level))
            ->exists();
        if (! $hasRegs) {
            return true;
        }
        $prev = ResultBatch::where(['school_id' => $b->school_id, 'programme_id' => $b->programme_id, 'academic_session_id' => $sessionId, 'level' => $level, 'semester' => $semester])->first();

        return $prev && in_array($prev->status, ['submitted', 'approved']);
    }

    /** Returns null when the user may enter scores in this batch, otherwise the reason they cannot. */
    public static function editBlockReason(User $user, ResultBatch $b): ?string
    {
        if (! $user->canAccessSchool($b->school_id)) {
            return 'You do not have access to this college.';
        }
        if ($b->status === 'approved') {
            return 'These results are approved and locked. Changes need an amendment request.';
        }
        if ($user->isSchool()) {
            if ($b->isKasuOwned()) {
                return 'Diploma 2, Second Semester results are entered by KASU.';
            }
            // KASU enables result entry per school per session (KASU's own D2 S2 entry is not affected).
            if ($msg = ResultEntryPermission::blockMessage($b->school_id, $b->academic_session_id)) {
                return $msg;
            }
            if ($b->status === 'submitted') {
                return 'These results have been submitted to KASU and can no longer be edited by the college.';
            }
        }
        if (! static::previousDone($b)) {
            return 'The previous semester must be submitted before this one opens.';
        }

        return null;
    }

    public static function isLate(ResultBatch $b): bool
    {
        if (in_array($b->status, ['submitted', 'approved'])) {
            return false;
        }
        $w = SemesterWindow::where('academic_session_id', $b->academic_session_id)->where('semester', $b->semester)->first();

        return $w && $w->deadline && Carbon::today()->gt($w->deadline);
    }
}

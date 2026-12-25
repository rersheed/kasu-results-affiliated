<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\MatricSequence;
use App\Models\Programme;
use App\Models\School;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Matric numbers: KASU/DE/{programme code}/{college code}/{yy}/{serial}, e.g. KASU/DE/QSE/IIS/25/1001.
 * yy is the start year of the student's entry session (2025/2026 → 25). Each programme + college +
 * entry session has its own counter in matric_sequences, starting at 1001; numbers are never reused
 * (the counter only moves forward, even when a student is deleted) and do not wrap past 9999.
 */
class MatricNumbers
{
    public const PREFIX = 'KASU/DE';

    public const FIRST = 1001;

    public const PATTERN = '#^KASU/DE/([A-Z0-9]+)/([A-Z0-9]+)/(\d{2})/(\d{4,})$#';

    public static function yearCode(AcademicSession $session): string
    {
        return str_pad((string) ($session->start_year % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "KASU/DE/DPE/CCK/25/" for this combination. */
    public static function stem(Programme $programme, School $school, AcademicSession $session): string
    {
        return self::PREFIX.'/'.strtoupper(trim((string) $programme->code)).'/'.strtoupper(trim((string) $school->code)).'/'.static::yearCode($session).'/';
    }

    public static function format(Programme $programme, School $school, AcademicSession $session, int $serial): string
    {
        return static::stem($programme, $school, $session).$serial;
    }

    /** A message for the KASU admin when the programme or college has no code, otherwise null. */
    public static function missingCode(?Programme $programme, ?School $school): ?string
    {
        $missing = [];
        if (! $programme || trim((string) $programme->code) === '') {
            $missing[] = 'the programme'.($programme ? ' "'.$programme->name.'"' : '');
        }
        if (! $school || trim((string) $school->code) === '') {
            $missing[] = 'the college'.($school ? ' "'.$school->name.'"' : '');
        }

        return $missing ? 'Students cannot be added yet: '.implode(' and ', $missing).' has no code, which the matric number needs. A KASU admin must set the code first.' : null;
    }

    public static function assertCodes(?Programme $programme, ?School $school, string $field = 'programme_id'): void
    {
        if ($msg = static::missingCode($programme, $school)) {
            throw ValidationException::withMessages([$field => $msg]);
        }
    }

    /** Is this number used by any student (as matric number or old registration number)? */
    public static function taken(string $number, ?int $ignoreStudentId = null): bool
    {
        return Student::where(fn ($q) => $q->where('matric_no', $number)->orWhere('reg_no', $number))
            ->when($ignoreStudentId, fn ($q) => $q->where('id', '!=', $ignoreStudentId))->exists();
    }

    /**
     * Issue the next number for this combination. Runs in a transaction with the counter row locked,
     * so two uploads at the same time can never get the same number.
     */
    public static function next(Programme $programme, School $school, AcademicSession $session): string
    {
        static::assertCodes($programme, $school);

        return DB::transaction(function () use ($programme, $school, $session) {
            $seq = static::lockedSequence($programme->id, $school->id, $session->id);
            $serial = max($seq->last_serial + 1, self::FIRST);
            // Skip anything already used (e.g. a number typed in for an existing student).
            while (static::taken(static::format($programme, $school, $session, $serial))) {
                $serial++;
            }
            $seq->update(['last_serial' => $serial]);

            return static::format($programme, $school, $session, $serial);
        });
    }

    protected static function lockedSequence(int $programmeId, int $schoolId, int $sessionId): MatricSequence
    {
        $key = ['programme_id' => $programmeId, 'school_id' => $schoolId, 'academic_session_id' => $sessionId];
        $seq = MatricSequence::where($key)->lockForUpdate()->first();
        if (! $seq) {
            try {
                MatricSequence::create($key + ['last_serial' => self::FIRST - 1]);
            } catch (\Illuminate\Database\QueryException) {
                // Created by a parallel request in the meantime; lock that row below.
            }
            $seq = MatricSequence::where($key)->lockForUpdate()->firstOrFail();
        }

        return $seq;
    }

    /**
     * Check a number typed in for a student (Excel "Matric number" column, or a KASU correction).
     * Returns an error message, or null when it can be kept.
     */
    public static function check(string $number, Programme $programme, School $school, AcademicSession $session, ?int $ignoreStudentId = null): ?string
    {
        $number = strtoupper(trim($number));
        if (! preg_match(self::PATTERN, $number, $m)) {
            return 'Matric number '.$number.' does not match the format KASU/DE/PROGRAMME/COLLEGE/YY/SERIAL, e.g. '.static::format($programme, $school, $session, self::FIRST);
        }
        $stem = static::stem($programme, $school, $session);
        if (! str_starts_with($number, $stem)) {
            return 'Matric number '.$number.' must start with '.$stem.' (programme, college and entry session of this student)';
        }
        if ((int) $m[4] < self::FIRST) {
            return 'Matric number serials start at '.self::FIRST;
        }
        if (static::taken($number, $ignoreStudentId)) {
            return 'Matric number '.$number.' is already used by another student';
        }

        return null;
    }

    /** Keep a typed-in number: move the counter past it so it is never issued again. */
    public static function reserve(string $number, Programme $programme, School $school, AcademicSession $session): string
    {
        $number = strtoupper(trim($number));
        preg_match(self::PATTERN, $number, $m);
        DB::transaction(function () use ($programme, $school, $session, $m) {
            $seq = static::lockedSequence($programme->id, $school->id, $session->id);
            if ((int) $m[4] > $seq->last_serial) {
                $seq->update(['last_serial' => (int) $m[4]]);
            }
        });

        return $number;
    }

    /** Numbers for students who have none, oldest first. Students that already have one are not touched. */
    public static function generateMissing(): array
    {
        $done = 0;
        $skipped = [];
        Student::whereNull('matric_no')->with(['programme', 'school', 'entrySession'])->orderBy('id')->chunkById(200, function ($students) use (&$done, &$skipped) {
            foreach ($students as $st) {
                if ($msg = static::missingCode($st->programme, $st->school)) {
                    $skipped[$msg] = true;

                    continue;
                }
                $st->update(['matric_no' => static::next($st->programme, $st->school, $st->entrySession)]);
                $done++;
            }
        });

        return ['generated' => $done, 'skipped' => array_keys($skipped)];
    }
}

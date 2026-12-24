<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Whether a school may enter results in a session. KASU enables a school once it has met its
 * requirements (fees, documents…). While blocked, the school can still sign in, view everything,
 * register students and do course registration, but cannot enter, upload or submit scores.
 *
 * A new session starts with a "blocked" row for every school, and so does a new school for the
 * current and later sessions. A school/session pair without a row (data from before this control
 * existed) counts as enabled.
 */
class ResultEntryPermission extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['enabled' => 'boolean', 'enabled_at' => 'datetime'];

    /** Cache of rows per request: "school-session" => row|false. */
    protected static array $memo = [];

    public function school()
    {
        return $this->belongsTo(School::class);
    }

    public function session()
    {
        return $this->belongsTo(AcademicSession::class, 'academic_session_id');
    }

    public function enabler()
    {
        return $this->belongsTo(User::class, 'enabled_by');
    }

    public static function flush(): void
    {
        static::$memo = [];
    }

    public static function for(int $schoolId, int $sessionId): ?self
    {
        $key = $schoolId.'-'.$sessionId;
        if (! array_key_exists($key, static::$memo)) {
            static::$memo[$key] = static::where('school_id', $schoolId)->where('academic_session_id', $sessionId)->first() ?? false;
        }

        return static::$memo[$key] ?: null;
    }

    public static function isEnabled(int $schoolId, int $sessionId): bool
    {
        return static::for($schoolId, $sessionId)?->enabled ?? true;
    }

    /** The message shown to the school while it is blocked, or null when entry is enabled. */
    public static function blockMessage(int $schoolId, int $sessionId): ?string
    {
        $row = static::for($schoolId, $sessionId);
        if (! $row || $row->enabled) {
            return null;
        }
        $name = AcademicSession::find($sessionId)?->name ?? 'this session';
        $msg = 'Result entry for '.$name.' is not yet enabled by KASU. Contact the Institute of Education.';

        return $row->note ? $msg.' Reason: '.$row->note : $msg;
    }

    /** Enable or block one school for one session, with an optional note; written to the audit log. */
    public static function set(int $schoolId, int $sessionId, bool $enabled, ?string $note, ?User $actor): self
    {
        $row = static::firstOrNew(['school_id' => $schoolId, 'academic_session_id' => $sessionId]);
        $before = $row->exists ? $row->only(['enabled', 'note']) : null;
        $row->fill([
            'enabled' => $enabled,
            'note' => filled($note) ? trim($note) : null,
            'enabled_by' => $actor?->id,
            'enabled_at' => now(),
        ])->save();
        static::$memo[$schoolId.'-'.$sessionId] = $row;
        AuditLog::record($enabled ? 'result_entry.enabled' : 'result_entry.blocked', 'school', $schoolId, $before,
            ['session_id' => $sessionId, 'enabled' => $enabled, 'note' => $row->note]);

        return $row;
    }

    /** A new session: every school starts blocked until a KASU admin enables it. */
    public static function blockAllFor(AcademicSession $session): int
    {
        $n = 0;
        foreach (School::pluck('id') as $schoolId) {
            static::firstOrCreate(['school_id' => $schoolId, 'academic_session_id' => $session->id], ['enabled' => false]);
            $n++;
        }
        static::flush();

        return $n;
    }

    /** A new school: blocked for the current session and any later ones until KASU enables it. */
    public static function blockNewSchool(School $school): void
    {
        $current = AcademicSession::current();
        $sessions = AcademicSession::when($current, fn ($q) => $q->where('start_year', '>=', $current->start_year))->pluck('id');
        foreach ($sessions as $sessionId) {
            static::firstOrCreate(['school_id' => $school->id, 'academic_session_id' => $sessionId], ['enabled' => false]);
        }
        static::flush();
    }

    /** school_id => row (or null) for one session, for lists of schools. */
    public static function mapFor(int $sessionId): Collection
    {
        return static::where('academic_session_id', $sessionId)->get()->keyBy('school_id');
    }

    /** The status as sent to the browser. */
    public static function present(?self $row): array
    {
        return [
            'enabled' => $row?->enabled ?? true,
            'note' => $row?->note,
            'at' => $row?->enabled_at?->toDateTimeString(),
        ];
    }
}

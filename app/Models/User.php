<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    public const ROLES = [
        'super_admin' => 'Super admin',
        'kasu_admin' => 'KASU result admin',
        'kasu_officer' => 'KASU result officer',
        'school_admin' => 'College admin',
        'school_officer' => 'College result officer',
    ];

    /** Roles that belong to one school (school_id set). */
    public const SCHOOL_ROLES = ['school_admin', 'school_officer'];

    protected $fillable = ['name', 'email', 'password', 'role', 'school_id', 'phone', 'must_change_password', 'is_active', 'can_manage_curriculum'];

    // 2FA secrets and lockout data never go to the browser (the user list is sent to the Users page).
    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'is_active' => 'boolean',
            'can_manage_curriculum' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'locked_until' => 'datetime',
        ];
    }

    /** Super admins and KASU admins must use two-step login; others may turn it on. */
    public function requiresTwoFactor(): bool
    {
        return in_array($this->role, ['super_admin', 'kasu_admin'], true);
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->two_factor_secret);
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    /** End every session of this user (deactivation, admin password reset, "log out other devices"). */
    public function deleteSessions(?string $exceptSessionId = null): int
    {
        return \Illuminate\Support\Facades\DB::table(config('session.table', 'sessions'))
            ->where('user_id', $this->id)
            ->when($exceptSessionId, fn ($q) => $q->where('id', '!=', $exceptSessionId))
            ->delete();
    }

    /** Create, copy, edit, activate, retire and map curricula, and override a student's curriculum. */
    public function canManageCurriculum(): bool
    {
        return $this->isKasuAdmin() || ($this->isKasu() && $this->can_manage_curriculum);
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }

    public function assignments()
    {
        return $this->hasMany(OfficerAssignment::class);
    }

    public function isKasu(): bool
    {
        return in_array($this->role, ['super_admin', 'kasu_admin', 'kasu_officer']);
    }

    public function isKasuAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'kasu_admin']);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /** Any school-side user (school admin or school result officer): sees only their own school. */
    public function isSchool(): bool
    {
        return in_array($this->role, self::SCHOOL_ROLES, true);
    }

    /** The school admin: manages students, registration, officers and submits results. */
    public function isSchoolAdmin(): bool
    {
        return $this->role === 'school_admin';
    }

    /** A school result officer: enters scores only for the courses the school admin assigned. */
    public function isSchoolOfficer(): bool
    {
        return $this->role === 'school_officer';
    }

    public function officerCourses()
    {
        return $this->hasMany(SchoolOfficerCourse::class);
    }

    /** "programme_id|COURSE CODE" keys a school officer is assigned for a session. */
    public function assignedCourseKeys(int $sessionId): array
    {
        return $this->officerCourses->where('academic_session_id', $sessionId)
            ->map(fn ($a) => $a->programme_id.'|'.$a->course_code)->values()->all();
    }

    /** Can this user see/act on a school's data? */
    public function canAccessSchool(int $schoolId): bool
    {
        if ($this->isKasuAdmin()) {
            return true;
        }
        if ($this->role === 'kasu_officer') {
            $a = $this->assignments;

            return $a->isEmpty() || $a->contains(fn ($x) => $x->school_id === null || $x->school_id === $schoolId);
        }

        return (int) $this->school_id === $schoolId;
    }

    public function canEnterCourse(int $schoolId, int $courseId, ?int $sessionId = null): bool
    {
        if ($this->isSchoolOfficer()) {
            if ((int) $this->school_id !== $schoolId || ! $sessionId) {
                return false;
            }
            $course = $this->courseKeyInfo($courseId);

            return $course && in_array($course, $this->assignedCourseKeys($sessionId), true);
        }
        if ($this->role !== 'kasu_officer') {
            return $this->canAccessSchool($schoolId);
        }
        $a = $this->assignments;
        if ($a->isEmpty()) {
            return true;
        }

        return $a->contains(fn ($x) => ($x->school_id === null || $x->school_id === $schoolId) && ($x->course_id === null || $x->course_id === $courseId));
    }

    /** Cache of course id => "programme_id|CODE" for this user object (one request). */
    protected array $courseKeys = [];

    protected function courseKeyInfo(int $courseId): ?string
    {
        if (! array_key_exists($courseId, $this->courseKeys)) {
            $c = Course::with('curriculum:id,programme_id')->find($courseId);
            $programmeId = $c?->curriculum?->programme_id ?? $c?->programme_id;
            $this->courseKeys[$courseId] = $c && $programmeId ? $programmeId.'|'.\App\Services\CurriculumEditor::normaliseCode($c->code) : null;
        }

        return $this->courseKeys[$courseId];
    }
}

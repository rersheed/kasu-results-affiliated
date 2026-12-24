<?php

namespace Tests;

use App\Models\AcademicSession;
use App\Models\Programme;
use App\Models\School;
use App\Models\User;
use App\Services\Grading;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Grading::flush();
        \App\Models\ResultEntryPermission::flush();
        $this->withoutVite();
    }

    /**
     * Most tests are about what a signed-in user can do, not about the login steps, so actingAs()
     * counts the two-step code as entered and the password as just confirmed. Tests of those steps
     * call actingAsFresh() instead.
     */
    public function actingAs(\Illuminate\Contracts\Auth\Authenticatable $user, $guard = null)
    {
        $this->withSession([
            \App\Http\Controllers\Auth\TwoFactorController::SESSION_KEY => true,
            'auth.password_confirmed_at' => time(),
        ]);

        return parent::actingAs($user, $guard);
    }

    /** Signed in, but without the two-step code or a recent password confirmation. */
    protected function actingAsFresh(User $user)
    {
        return parent::actingAs($user);
    }

    /** Load the demo data: two schools, a full four-semester class and a new class. */
    protected function demo(): void
    {
        Storage::fake('public');
        $this->seed(DemoSeeder::class);
        Grading::flush();
        Cache::flush();
    }

    protected function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    protected function admin(): User { return $this->user('admin@kasu.edu.ng'); }
    protected function admin2(): User { return $this->user('admin2@kasu.edu.ng'); }
    protected function super(): User
    {
        $u = $this->user('superadmin@kasu.edu.ng');
        if ($u->must_change_password) {
            $u->forceFill(['must_change_password' => false])->save();
        }

        return $u;
    }
    protected function unity(): User { return $this->user('school@unitycollege.example'); }
    protected function crescent(): User { return $this->user('school@crescent.example'); }

    /** The course with this code that students of the scope's class are registered for. */
    protected function scopeCourse(array $scope, string $code): \App\Models\Course
    {
        return \App\Models\Course::where('code', $code)->whereHas('registrations', fn ($q) => $q
            ->where('academic_session_id', $scope['session_id'])->where('semester', $scope['semester'])
            ->whereHas('student', fn ($s) => $s->where('school_id', $scope['school_id'])->where('programme_id', $scope['programme_id'])))
            ->firstOrFail();
    }

    protected function curriculum(string $name): \App\Models\Curriculum
    {
        return \App\Models\Curriculum::where('name', $name)->firstOrFail();
    }

    protected function scope(string $schoolCode, int $year, int $level, int $semester, string $prog = 'DPE'): array
    {
        return [
            'school_id' => School::where('code', $schoolCode)->value('id'),
            'programme_id' => Programme::where('code', $prog)->value('id'),
            'session_id' => AcademicSession::byYear($year)->id,
            'level' => $level,
            'semester' => $semester,
        ];
    }
}

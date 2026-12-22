<?php

namespace Tests\Feature;

use App\Models\Curriculum;
use App\Models\Student;
use App\Services\ResultCalculator;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Runs the curriculum migration over data stored the old way (one course structure per session)
 * and checks that registrations, scores and results come through unchanged.
 * Not wrapped in a transaction, like a real migration (SQLite rebuilds tables there).
 */
class CurriculumMigrationTest extends TestCase
{
    use DatabaseMigrations;

    protected function snapshot(): array
    {
        return [
            'registrations' => DB::table('course_registrations')->orderBy('id')->get(['id', 'student_id', 'course_id', 'academic_session_id', 'semester', 'is_carry_over'])->map(fn ($r) => (array) $r)->all(),
            'scores' => DB::table('scores')->orderBy('id')->get(['id', 'course_registration_id', 'ca', 'exam', 'total', 'grade', 'grade_point', 'special_code'])->map(fn ($r) => (array) $r)->all(),
            'results' => $this->results(),
            'courses' => DB::table('courses')->orderBy('id')->get(['id', 'code', 'title', 'credit_units', 'level', 'semester', 'type'])->map(fn ($r) => (array) $r)->all(),
            'enrollments' => DB::table('enrollments')->count(),
            'assignments' => DB::table('officer_assignments')->count(),
        ];
    }

    protected function results(): array
    {
        return DB::table('semester_results')->orderBy('student_id')->orderBy('academic_session_id')->orderBy('semester')
            ->get(['student_id', 'academic_session_id', 'level', 'semester', 'tcr', 'tce', 'twp', 'gpa', 'ctcr', 'ctce', 'ctwp', 'cgpa', 'remark', 'outstanding'])
            ->map(fn ($r) => array_map(fn ($v) => is_numeric($v) ? (float) $v : $v, (array) $r))->all();
    }

    public function test_migration_keeps_every_registration_and_result_unchanged(): void
    {
        $this->demo();
        // An officer assigned to one course: rebuilding the courses table must not cascade-delete it.
        $officer = $this->user('officer@kasu.edu.ng');
        DB::table('officer_assignments')->insert(['user_id' => $officer->id, 'school_id' => null, 'course_id' => DB::table('courses')->value('id')]);

        // Back to the old layout: courses carry academic_session_id, no curricula.
        // Roll back to just before the curriculum migration (later migrations go back first).
        $steps = DB::table('migrations')->where('migration', '>=', '2026_12_23_000100_curriculum_per_intake')->count();
        $this->artisan('migrate:rollback', ['--step' => $steps])->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('courses', 'academic_session_id'));
        $this->assertFalse(Schema::hasTable('curricula'));
        $this->assertSame(0, DB::table('courses')->whereNull('academic_session_id')->count());
        $before = $this->snapshot();
        $this->assertNotEmpty($before['results']);

        // Forward again: each (programme, session) structure becomes a curriculum.
        $this->artisan('migrate')->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('courses', 'academic_session_id'));
        $this->assertSame($before, $this->snapshot());

        $names = Curriculum::orderBy('name')->pluck('name')->all();
        $this->assertSame(['DIS 2024/2025 curriculum', 'DPE 2024/2025 curriculum', 'DPE 2025/2026 curriculum'], $names);
        $this->assertSame(0, DB::table('courses')->whereNull('curriculum_id')->count());
        $this->assertSame(0, Student::whereNull('curriculum_id')->count());
        foreach (Student::with(['curriculum', 'entrySession'])->get() as $st) {
            $this->assertSame($st->programme->code.' '.$st->entrySession->name.' curriculum', $st->curriculum->name);
        }
        $this->assertSame(3, DB::table('curriculum_intakes')->count());
        $this->assertSame(9, DB::table('elective_rules')->count()); // 3 curricula x 3 semesters with electives

        // Recalculating everything under the new layout gives exactly the stored results.
        ResultCalculator::recomputeStudents(Student::pluck('id'));
        $this->assertSame($before['results'], $this->results());
    }
}

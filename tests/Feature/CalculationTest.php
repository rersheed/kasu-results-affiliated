<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\ClassBand;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Curriculum;
use App\Models\CurriculumIntake;
use App\Models\Programme;
use App\Models\School;
use App\Models\SemesterResult;
use App\Models\Setting;
use App\Models\Student;
use App\Models\User;
use App\Services\Grading;
use App\Services\RegistrationService;
use App\Services\ResultCalculator;
use App\Services\ScoreService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalculationTest extends TestCase
{
    use RefreshDatabase;

    protected Student $st;
    protected User $u;
    protected AcademicSession $s1;
    protected AcademicSession $s2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->s1 = AcademicSession::byYear(2024);
        $this->s2 = AcademicSession::byYear(2025);
        $p = Programme::create(['name' => 'Test Programme', 'code' => 'TP']);
        $cur = Curriculum::create(['programme_id' => $p->id, 'name' => 'TP Curriculum', 'status' => 'active']);
        CurriculumIntake::create(['programme_id' => $p->id, 'entry_session_id' => $this->s1->id, 'curriculum_id' => $cur->id]);
        foreach ([['A101', 2, 1, 1], ['A103', 3, 1, 1], ['A105', 1, 1, 1], ['A102', 3, 1, 2], ['B201', 2, 2, 1]] as [$code, $cu, $l, $s]) {
            Course::create(['programme_id' => $p->id, 'curriculum_id' => $cur->id, 'code' => $code, 'title' => $code, 'credit_units' => $cu, 'level' => $l, 'semester' => $s, 'type' => 'core']);
        }
        $school = School::create(['name' => 'Test School', 'code' => 'TS', 'email' => 't@example.com']);
        $school->programmes()->attach($p->id);
        $this->u = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'x', 'role' => 'school_admin', 'school_id' => $school->id]);
        $this->st = RegistrationService::createStudent(['programme_id' => $p->id, 'surname' => 'Test', 'other_names' => 'One', 'dob' => '2004-01-01'], $school, $this->s1);
    }

    protected function score(string $code, $total, ?AcademicSession $sess = null, ?string $special = null): void
    {
        $reg = CourseRegistration::where('student_id', $this->st->id)->whereHas('course', fn ($q) => $q->where('code', $code))
            ->where('academic_session_id', ($sess ?? $this->s1)->id)->firstOrFail();
        ScoreService::save($reg, ['ca' => null, 'exam' => null, 'total' => $total, 'special_code' => $special], $this->u);
    }

    protected function semResult(AcademicSession $sess, int $sem): SemesterResult
    {
        ResultCalculator::recomputeStudent($this->st);

        return SemesterResult::where(['student_id' => $this->st->id, 'academic_session_id' => $sess->id, 'semester' => $sem])->firstOrFail();
    }

    public function test_default_grading_scale_maps_scores_to_grades(): void
    {
        $id = $this->s1->id;
        $this->assertSame(['A', 5.0], Grading::grade(70, $id));
        $this->assertSame(['B', 4.0], Grading::grade(69.5, $id));
        $this->assertSame(['C', 3.0], Grading::grade(50, $id));
        $this->assertSame(['D', 2.0], Grading::grade(45, $id));
        $this->assertSame(['E', 1.0], Grading::grade(40, $id));
        $this->assertSame(['F', 0.0], Grading::grade(39, $id));
        $this->assertSame(['A', 5.0], Grading::grade(100, $id));
    }

    public function test_gpa_is_weighted_by_credit_units(): void
    {
        // A101 2CU A(5)=10, A103 3CU C(3)=9, A105 1CU B(4)=4 => 23/6 = 3.83
        $this->score('A101', 72);
        $this->score('A103', 55);
        $this->score('A105', 61);
        $r = $this->semResult($this->s1, 1);
        $this->assertSame(6, $r->tcr);
        $this->assertSame(6, $r->tce);
        $this->assertEquals(23, $r->twp);
        $this->assertEquals(3.83, $r->gpa);
        $this->assertEquals(3.83, $r->cgpa);
        $this->assertSame('Pass', $r->remark);
    }

    public function test_cgpa_accumulates_across_semesters(): void
    {
        $this->score('A101', 72); $this->score('A103', 55); $this->score('A105', 61); // 23 / 6
        $this->score('A102', 45); // D 2 x 3 = 6 / 3
        $r = $this->semResult($this->s1, 2);
        $this->assertEquals(2.0, $r->gpa);
        $this->assertSame(9, $r->ctcr);
        $this->assertEquals(29, $r->ctwp);
        $this->assertEquals(3.22, $r->cgpa); // 29 / 9
    }

    public function test_failed_course_is_carried_over_and_both_attempts_count_by_default(): void
    {
        $this->score('A101', 30); // F, 2CU
        $this->score('A103', 60); $this->score('A105', 60); // B, B => 16 over 6 total CU (incl fail)
        $r1 = $this->semResult($this->s1, 1);
        $this->assertSame(4, $r1->tce);
        $this->assertSame(6, $r1->tcr);
        $this->assertSame('A101', $r1->remark);
        $this->assertEquals(['A101'], $r1->outstanding);

        // Registered for next session: carry-over added in the same semester.
        RegistrationService::addCarryOvers($this->st, $this->s2);
        $co = CourseRegistration::where('student_id', $this->st->id)->where('academic_session_id', $this->s2->id)->whereHas('course', fn ($q) => $q->where('code', 'A101'))->first();
        $this->assertNotNull($co);
        $this->assertTrue($co->is_carry_over);
        $this->assertSame(1, $co->semester);

        $this->score('A101', 60, $this->s2); // pass the retake: B 4 x 2 = 8
        $this->score('B201', 70, $this->s2); // A 5 x 2 = 10
        $r = $this->semResult($this->s2, 1);
        $this->assertSame('Pass', $r->remark);
        // Both attempts: 16 + 8 + 10 = 34 over 6 + 2 + 2 = 10 => 3.40
        $this->assertSame(10, $r->ctcr);
        $this->assertEquals(3.40, $r->cgpa);
    }

    public function test_replace_rule_keeps_only_the_latest_attempt(): void
    {
        Setting::put('carry_over_rule', 'replace');
        $this->score('A101', 30); $this->score('A103', 60); $this->score('A105', 60);
        RegistrationService::addCarryOvers($this->st, $this->s2);
        $this->score('A101', 60, $this->s2);
        $this->score('B201', 70, $this->s2);
        $r = $this->semResult($this->s2, 1);
        // Latest attempts only: A101 8, A103 12, A105 4, B201 10 = 34 over 8 => 4.25
        $this->assertSame(8, $r->ctcr);
        $this->assertEquals(4.25, $r->cgpa);
    }

    public function test_absent_counts_as_fail_and_incomplete_is_left_out(): void
    {
        $this->score('A101', null, null, 'ABS');
        $this->score('A103', 70);
        $this->score('A105', null, null, 'INC');
        $r = $this->semResult($this->s1, 1);
        // ABS: 2CU x 0 counted; INC excluded. 15 / 5 = 3.00
        $this->assertSame(5, $r->tcr);
        $this->assertEquals(3.0, $r->gpa);
        $this->assertSame('A101; INC: A105', $r->remark);
    }

    public function test_probation_remark_when_cgpa_is_below_setting(): void
    {
        Setting::put('probation_cgpa', '1.50');
        $this->score('A101', 41); $this->score('A103', 30); $this->score('A105', 41);
        $r = $this->semResult($this->s1, 1);
        $this->assertStringStartsWith('Probation', $r->remark);
    }

    public function test_remark_lists_missing_scores_and_says_pass_otherwise(): void
    {
        $this->score('A101', 72);
        $r = $this->semResult($this->s1, 1);
        $this->assertSame('No score: A103, A105', $r->remark);
        $this->score('A103', 60);
        $this->score('A105', 60);
        $this->assertSame('Pass', $this->semResult($this->s1, 1)->remark);
        $this->assertSame('Awaiting results', $this->semResult($this->s1, 2)->remark);
    }

    public function test_class_of_diploma_from_bands(): void
    {
        $this->assertSame('Distinction', ClassBand::labelFor(4.6));
        $this->assertSame('Credit', ClassBand::labelFor(3.5));
        $this->assertSame('Merit', ClassBand::labelFor(2.4));
        $this->assertSame('Pass', ClassBand::labelFor(1.2));
    }

    public function test_grading_scale_is_per_session(): void
    {
        \App\Models\GradingScale::where('academic_session_id', $this->s2->id)->delete();
        foreach ([[60, 100, 'A', 4], [0, 59.99, 'F', 0]] as [$a, $b, $g, $p]) {
            \App\Models\GradingScale::create(['academic_session_id' => $this->s2->id, 'min_score' => $a, 'max_score' => $b, 'grade' => $g, 'grade_point' => $p]);
        }
        Grading::flush();
        $this->assertSame(['B', 4.0], Grading::grade(65, $this->s1->id));
        $this->assertSame(['A', 4.0], Grading::grade(65, $this->s2->id));
    }

    public function test_core_courses_are_registered_automatically_and_backlog_enrolled(): void
    {
        $this->assertSame(4, CourseRegistration::where('student_id', $this->st->id)->where('academic_session_id', $this->s1->id)->count());
        $this->assertSame(1, CourseRegistration::where('student_id', $this->st->id)->where('academic_session_id', $this->s2->id)->count());
        $this->assertSame(2, $this->st->enrollments()->count());
    }
}

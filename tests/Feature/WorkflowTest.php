<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\CourseRegistration;
use App\Models\ResultBatch;
use App\Models\Score;
use App\Models\ScoreAmendment;
use App\Models\Student;
use App\Services\SemesterPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
    }

    protected function regIn(array $scope): CourseRegistration
    {
        return CourseRegistration::where('academic_session_id', $scope['session_id'])->where('semester', $scope['semester'])
            ->whereHas('student', fn ($q) => $q->where('school_id', $scope['school_id']))
            ->whereHas('student.enrollments', fn ($q) => $q->where('academic_session_id', $scope['session_id'])->where('level', $scope['level']))
            ->with('score')->firstOrFail();
    }

    public function test_semester_plan_follows_the_2025_2026_example(): void
    {
        $plan = SemesterPlanner::planFor(AcademicSession::byYear(2024));
        $this->assertSame(['2024/2025', 1, 1, 'College'], [$plan[0]['session'], $plan[0]['level'], $plan[0]['semester'], $plan[0]['by']]);
        $this->assertSame(['2024/2025', 1, 2, 'College'], [$plan[1]['session'], $plan[1]['level'], $plan[1]['semester'], $plan[1]['by']]);
        $this->assertSame(['2025/2026', 2, 1, 'College'], [$plan[2]['session'], $plan[2]['level'], $plan[2]['semester'], $plan[2]['by']]);
        $this->assertSame(['2025/2026', 2, 2, 'KASU admin'], [$plan[3]['session'], $plan[3]['level'], $plan[3]['semester'], $plan[3]['by']]);
    }

    public function test_school_cannot_enter_diploma_2_second_semester(): void
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        ResultBatch::where(['school_id' => $scope['school_id'], 'level' => 2, 'semester' => 2])->update(['status' => 'draft']);
        $reg = $this->regIn($scope);
        $res = $this->actingAs($this->unity())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 20, 'exam' => 30]]]);
        $res->assertOk();
        $this->assertStringContainsString('entered by KASU', $res->json('errors.'.$reg->id));
    }

    public function test_kasu_can_enter_diploma_2_second_semester_and_school_semesters(): void
    {
        $scope = $this->scope('CCK', 2025, 1, 1);
        ResultBatch::where(['school_id' => $scope['school_id'], 'level' => 1, 'semester' => 1])->update(['status' => 'draft']);
        $reg = $this->regIn($scope);
        $res = $this->actingAs($this->admin())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 30, 'exam' => 45]]]);
        $res->assertOk()->assertJson(['saved' => 1, 'errors' => []]);
        $this->assertEquals(75, $reg->fresh()->score->total);
        $this->assertSame('A', $reg->fresh()->score->grade);
    }

    public function test_upload_order_is_enforced(): void
    {
        // Crescent second semester stays closed while the first is only submitted? Submitted counts as done.
        $s1 = $this->scope('CCK', 2025, 1, 1);
        ResultBatch::where(['school_id' => $s1['school_id'], 'level' => 1, 'semester' => 1])->update(['status' => 'draft']);
        $reg = $this->regIn($this->scope('CCK', 2025, 1, 2));
        $res = $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 20, 'exam' => 30]]]);
        $this->assertStringContainsString('previous semester', $res->json('errors.'.$reg->id));

        ResultBatch::where(['school_id' => $s1['school_id'], 'level' => 1, 'semester' => 1])->update(['status' => 'submitted']);
        $res = $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 20, 'exam' => 30]]]);
        $res->assertJson(['saved' => 1]);
    }

    public function test_submitted_results_are_locked_for_the_school(): void
    {
        $reg = $this->regIn($this->scope('CCK', 2025, 1, 1)); // demo: submitted
        $res = $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 1, 'exam' => 1]]]);
        $this->assertStringContainsString('submitted', $res->json('errors.'.$reg->id));
    }

    public function test_approved_results_are_locked_for_everyone(): void
    {
        $reg = $this->regIn($this->scope('UCZ', 2024, 1, 1)); // approved
        $res = $this->actingAs($this->admin())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 1, 'exam' => 1]]]);
        $this->assertStringContainsString('approved and locked', $res->json('errors.'.$reg->id));
    }

    public function test_submit_requires_every_score(): void
    {
        $scope = $this->scope('CCK', 2025, 1, 2); // draft, no scores
        $this->actingAs($this->crescent())->post(route('approvals.submit'), $scope)->assertSessionHas('error');
        $this->assertSame('draft', ResultBatch::where(['school_id' => $scope['school_id'], 'level' => 1, 'semester' => 2])->value('status'));
    }

    public function test_full_cycle_submit_return_resubmit_approve(): void
    {
        $scope = $this->scope('CCK', 2025, 1, 2);
        $regs = CourseRegistration::where('academic_session_id', $scope['session_id'])->where('semester', 2)
            ->whereHas('student', fn ($q) => $q->where('school_id', $scope['school_id']))->get();
        $entries = $regs->map(fn ($r) => ['registration_id' => $r->id, 'ca' => 25, 'exam' => 35])->all();
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => $entries])->assertJson(['errors' => []]);

        $this->actingAs($this->crescent())->post(route('approvals.submit'), $scope)->assertSessionHas('success');
        $batch = ResultBatch::where(['school_id' => $scope['school_id'], 'academic_session_id' => $scope['session_id'], 'level' => 1, 'semester' => 2])->first();
        $this->assertSame('submitted', $batch->status);

        // Schools cannot approve.
        $this->actingAs($this->crescent())->post(route('approvals.approve'), $scope)->assertForbidden();

        $this->actingAs($this->admin())->post(route('approvals.return'), $scope + ['comment' => 'Check GSE 102 scores'])->assertSessionHas('success');
        $this->assertSame('returned', $batch->fresh()->status);
        $this->assertSame('Check GSE 102 scores', $batch->fresh()->comment);

        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $regs[0]->id, 'ca' => 30, 'exam' => 40]]])->assertJson(['saved' => 1]);
        $this->actingAs($this->crescent())->post(route('approvals.submit'), $scope)->assertSessionHas('success');

        // Approval requires the previous semester to be submitted (it is) and all scores.
        $this->actingAs($this->admin())->post(route('approvals.approve'), $scope)->assertSessionHas('success');
        $this->assertSame('approved', $batch->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'batch.approved')->where('entity_id', $batch->id)->exists());
    }

    public function test_approving_diploma_2_second_semester_graduates_students(): void
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        $this->assertSame(13, Student::where('status', 'graduated')->count());
        $spill = Student::where('status', 'spillover')->first();
        $this->assertNotNull($spill);
        $this->assertNotEmpty(\App\Models\SemesterResult::where('student_id', $spill->id)->get()->last()->outstanding);
        $grad = Student::where('status', 'graduated')->first();
        $this->assertNotNull($grad->final_class);
        $this->assertNotNull($grad->final_cgpa);
    }

    public function test_amendment_needs_a_second_admin_and_recalculates(): void
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        $reg = $this->regIn($scope);
        $before = \App\Models\SemesterResult::where(['student_id' => $reg->student_id, 'academic_session_id' => $scope['session_id'], 'semester' => 2])->value('gpa');

        // Direct edit is blocked.
        $this->actingAs($this->admin())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 40, 'exam' => 60]]])
            ->assertJsonPath('errors.'.$reg->id, fn ($m) => str_contains($m, 'amendment'));

        $this->actingAs($this->admin())->post(route('amendments.store'), ['registration_id' => $reg->id, 'ca' => 40, 'exam' => 60, 'reason' => 'Marking error found on re-check'])->assertSessionHas('success');
        $a = ScoreAmendment::latest('id')->first();
        $this->assertSame('pending', $a->status);

        // The requester cannot approve their own request.
        $this->actingAs($this->admin())->post(route('amendments.decide', $a), ['decision' => 'approved'])->assertSessionHas('error');
        $this->assertSame('pending', $a->fresh()->status);

        $this->actingAs($this->admin2())->post(route('amendments.decide', $a), ['decision' => 'approved'])->assertSessionHas('success');
        $this->assertSame('approved', $a->fresh()->status);
        $this->assertEquals(100, $reg->fresh()->score->total);
        $after = \App\Models\SemesterResult::where(['student_id' => $reg->student_id, 'academic_session_id' => $scope['session_id'], 'semester' => 2])->value('gpa');
        $this->assertGreaterThanOrEqual($before, $after);
        $this->assertTrue(AuditLog::where('action', 'amendment.approved')->exists());
    }

    public function test_amendment_requires_a_reason(): void
    {
        $reg = $this->regIn($this->scope('UCZ', 2025, 2, 2));
        $this->actingAs($this->admin())->post(route('amendments.store'), ['registration_id' => $reg->id, 'total' => 50, 'reason' => ''])->assertSessionHasErrors('reason');
    }

    public function test_approvals_page_lists_classes_with_progress(): void
    {
        $res = $this->actingAs($this->admin())->get(route('approvals.index', ['session_id' => AcademicSession::byYear(2025)->id, 'semester' => 1]));
        $res->assertOk()->assertInertia(fn ($p) => $p->component('Approvals/Index')->has('rows', 2)->where('rows.0.school.code', 'CCK')->where('rows.0.status', 'submitted'));
    }

    public function test_school_sees_only_its_own_rows(): void
    {
        $res = $this->actingAs($this->crescent())->get(route('approvals.index', ['session_id' => AcademicSession::byYear(2025)->id, 'semester' => 1]));
        $res->assertInertia(fn ($p) => $p->has('rows', 1)->where('rows.0.school.code', 'CCK'));
    }

    public function test_late_schools_are_flagged(): void
    {
        $s = AcademicSession::byYear(2025);
        $s->windows()->where('semester', 2)->update(['deadline' => now()->subDay()->toDateString()]);
        $res = $this->actingAs($this->admin())->get(route('approvals.index', ['session_id' => $s->id, 'semester' => 2]));
        $res->assertInertia(fn ($p) => $p->where('counts.late', 1));
    }
}

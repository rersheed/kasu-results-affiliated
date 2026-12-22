<?php

namespace Tests\Feature;

use App\Exceptions\NoCurriculumException;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Curriculum;
use App\Models\CurriculumIntake;
use App\Models\Programme;
use App\Models\School;
use App\Models\SemesterResult;
use App\Models\Student;
use App\Models\User;
use App\Services\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurriculumTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
    }

    protected function dpe(): Programme
    {
        return Programme::where('code', 'DPE')->first();
    }

    protected function officer(): User
    {
        return $this->user('officer@kasu.edu.ng');
    }

    protected function newStudent(string $school, int $entryYear, string $surname): Student
    {
        return RegistrationService::createStudent(
            ['programme_id' => $this->dpe()->id, 'surname' => $surname, 'other_names' => 'Test Student', 'dob' => '2006-05-05'],
            School::where('code', $school)->first(), AcademicSession::byYear($entryYear)
        );
    }

    public function test_two_intakes_of_one_school_in_the_same_session_get_different_core_courses(): void
    {
        $old = $this->curriculum('DPE 2024 Curriculum');
        $new = $this->curriculum('DPE 2025 Curriculum');
        // A late 2024 entrant (Diploma 2 in 2025/2026) and a 2025 entrant (Diploma 1 in 2025/2026), same school.
        $a = $this->newStudent('UCZ', 2024, 'Older');
        $b = $this->newStudent('UCZ', 2025, 'Newer');
        $this->assertSame($old->id, $a->curriculum_id);
        $this->assertSame($new->id, $b->curriculum_id);

        $s2 = AcademicSession::byYear(2025);
        $coursesIn = fn ($st) => CourseRegistration::where('student_id', $st->id)->where('academic_session_id', $s2->id)->with('course')->get()->pluck('course');
        $this->assertTrue($coursesIn($a)->every(fn ($c) => $c->curriculum_id === $old->id));
        $this->assertTrue($coursesIn($b)->every(fn ($c) => $c->curriculum_id === $new->id));

        // At the same level the two intakes have different courses: EDU 113 was revised for 2025.
        $d1 = fn ($st) => CourseRegistration::where('student_id', $st->id)->whereHas('course', fn ($q) => $q->where('level', 1)->where('type', 'core'))->pluck('course_id');
        $this->assertCount(0, $d1($a)->intersect($d1($b)));
        $edu113 = fn ($cur) => $cur->courses()->where('code', 'EDU 113')->first();
        $this->assertSame(3, $edu113($old)->credit_units);
        $this->assertSame(2, $edu113($new)->credit_units);
        $this->assertTrue($d1($b)->contains($edu113($new)->id));
        // The new elective exists only in the 2025 curriculum.
        $this->assertTrue($new->courses()->where('code', 'PES 217')->exists());
        $this->assertFalse($old->courses()->where('code', 'PES 217')->exists());
    }

    public function test_new_student_gets_the_cores_of_their_intake_and_an_unmapped_intake_is_blocked(): void
    {
        $p = $this->dpe();
        $st = $this->newStudent('CCK', 2025, 'Mapped');
        $cores = $this->curriculum('DPE 2025 Curriculum')->courses()->where('level', 1)->where('type', 'core')->pluck('id')->sort()->values();
        $this->assertEquals($cores, CourseRegistration::where('student_id', $st->id)->pluck('course_id')->sort()->values());

        // A new session whose DPE intake is not mapped.
        $this->actingAs($this->admin())->post(route('admin.sessions.store'), ['start_year' => 2026, 'copy_setup' => true, 'intakes' => [['programme_id' => $p->id, 'curriculum_id' => null]]])->assertSessionHas('success');
        $s3 = AcademicSession::byYear(2026);
        $this->assertNull(Curriculum::forIntake($p->id, $s3->id));
        $message = 'No curriculum is set for the 2026/2027 intake of DPE. Ask KASU to assign one.';
        $this->actingAs($this->crescent())->post(route('students.store'), [
            'surname' => 'Blocked', 'other_names' => 'New Student', 'dob' => '2006-01-01', 'programme_id' => $p->id, 'entry_session_id' => $s3->id,
        ])->assertSessionHasErrors(['entry_session_id' => $message]);
        $this->assertFalse(Student::where('surname', 'Blocked')->exists());

        try {
            $this->newStudent('CCK', 2026, 'Direct');
            $this->fail('Expected the enrolment to be refused.');
        } catch (NoCurriculumException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        // An existing student whose intake has no curriculum cannot be enrolled either.
        $orphan = Student::where('school_id', School::where('code', 'CCK')->value('id'))->first();
        $orphan->update(['curriculum_id' => null]);
        CurriculumIntake::where(['programme_id' => $p->id, 'entry_session_id' => $orphan->entry_session_id])->delete();
        $this->expectException(NoCurriculumException::class);
        RegistrationService::enroll($orphan->fresh(), $s3, 2);
    }

    public function test_mapping_the_intake_lets_the_school_register_students(): void
    {
        $p = $this->dpe();
        $this->actingAs($this->admin())->post(route('admin.sessions.store'), ['start_year' => 2026, 'intakes' => [['programme_id' => $p->id, 'curriculum_id' => null]]]);
        $s3 = AcademicSession::byYear(2026);
        $cur = $this->curriculum('DPE 2025 Curriculum');
        $this->actingAs($this->admin())->put(route('admin.intakes.save'), ['programme_id' => $p->id, 'entry_session_id' => $s3->id, 'curriculum_id' => $cur->id])->assertSessionHas('success');
        $this->actingAs($this->crescent())->post(route('students.store'), [
            'surname' => 'Allowed', 'other_names' => 'New Student', 'dob' => '2006-01-01', 'programme_id' => $p->id, 'entry_session_id' => $s3->id,
        ])->assertSessionHas('success');
        $this->assertSame($cur->id, Student::where('surname', 'Allowed')->value('curriculum_id'));
        $this->assertTrue(AuditLog::where('action', 'intake.mapped')->exists());

        // A draft cannot be mapped.
        $draft = $cur->load(['courses', 'electiveRules'])->copyAs('DPE Draft');
        $this->actingAs($this->admin())->put(route('admin.intakes.save'), ['programme_id' => $p->id, 'entry_session_id' => $s3->id, 'curriculum_id' => $draft->id])->assertSessionHasErrors('curriculum_id');
    }

    public function test_new_session_maps_the_new_intake_to_the_previous_intakes_curriculum_by_default(): void
    {
        $this->actingAs($this->admin())->post(route('admin.sessions.store'), ['start_year' => 2026, 'copy_setup' => true])->assertSessionHas('success');
        $s3 = AcademicSession::byYear(2026);
        $this->assertSame($this->curriculum('DPE 2025 Curriculum')->id, Curriculum::forIntake($this->dpe()->id, $s3->id)?->id);
        $this->assertSame($this->curriculum('DIS 2024 Curriculum')->id, Curriculum::forIntake(Programme::where('code', 'DIS')->value('id'), $s3->id)?->id);
        // No courses are copied any more.
        $this->assertSame(0, Course::whereNotIn('curriculum_id', Curriculum::pluck('id'))->count());
    }

    public function test_copying_a_curriculum_duplicates_all_four_semesters_and_elective_rules_into_a_draft(): void
    {
        $src = $this->curriculum('DPE 2025 Curriculum');
        $this->actingAs($this->admin())->post(route('admin.curricula.copy', $src), ['name' => 'DPE 2026 Curriculum'])->assertRedirect();
        $copy = $this->curriculum('DPE 2026 Curriculum');
        $this->assertSame('draft', $copy->status);
        $this->assertSame($src->programme_id, $copy->programme_id);
        $key = fn ($c) => $c->courses()->orderBy('code')->get()->map(fn ($x) => [$x->code, $x->title, $x->credit_units, $x->level, $x->semester, $x->type])->all();
        $this->assertSame($key($src), $key($copy));
        foreach ([[1, 1], [1, 2], [2, 1], [2, 2]] as [$l, $s]) {
            $this->assertTrue($copy->courses()->where('level', $l)->where('semester', $s)->exists(), "D$l S$s copied");
        }
        $rules = fn ($c) => $c->electiveRules()->orderBy('level')->orderBy('semester')->get(['level', 'semester', 'min_units', 'max_units'])->toArray();
        $this->assertSame($rules($src), $rules($copy));
        $this->assertCount(0, $copy->courses()->pluck('id')->intersect($src->courses()->pluck('id')));
        $this->assertTrue(AuditLog::where('action', 'curriculum.copied')->where('entity_id', $copy->id)->exists());

        // A draft can be edited freely, activated and deleted only while unused.
        $c = $copy->courses()->where('code', 'PES 217')->first();
        $this->actingAs($this->admin())->delete(route('admin.curricula.courses.destroy', [$copy, $c]))->assertSessionHas('success');
        $this->actingAs($this->admin())->post(route('admin.curricula.status', $copy), ['status' => 'active'])->assertSessionHas('success');
        $this->assertSame('active', $copy->fresh()->status);
        $this->actingAs($this->admin())->delete(route('admin.curricula.destroy', $copy))->assertSessionHas('error');
        // A retired curriculum is read-only.
        $this->actingAs($this->admin())->post(route('admin.curricula.status', $copy), ['status' => 'retired'])->assertSessionHas('success');
        $this->actingAs($this->admin())->post(route('admin.curricula.courses.store', $copy), ['code' => 'X 101', 'title' => 'X', 'credit_units' => 2, 'level' => 1, 'semester' => 1, 'type' => 'core'])->assertSessionHas('error');
    }

    public function test_editing_an_active_curriculum_recalculates_and_protects_used_courses(): void
    {
        $cur = $this->curriculum('DPE 2024 Curriculum');
        $course = $cur->courses()->where('code', 'EDU 111')->first();
        $s1 = AcademicSession::byYear(2024);
        $student = CourseRegistration::where('course_id', $course->id)->value('student_id');
        $before = SemesterResult::where(['student_id' => $student, 'academic_session_id' => $s1->id, 'semester' => 1])->first();
        $lastBefore = SemesterResult::where('student_id', $student)->orderByDesc('ctcr')->first();

        // Credit units change: GPA and CGPA are recalculated for everyone registered.
        $this->actingAs($this->admin())->put(route('admin.curricula.courses.update', [$cur, $course]), $course->only(['code', 'level', 'semester', 'type']) + ['title' => 'Introduction to Education (revised)', 'credit_units' => 4])->assertSessionHas('success');
        $this->assertSame(4, $course->fresh()->credit_units);
        $this->assertSame('Introduction to Education (revised)', $course->fresh()->title);
        $after = SemesterResult::where(['student_id' => $student, 'academic_session_id' => $s1->id, 'semester' => 1])->first();
        $this->assertSame($before->tcr + 2, $after->tcr);
        $this->assertNotEquals((float) $before->gpa, (float) $after->gpa);
        $this->assertSame($lastBefore->ctcr + 2, SemesterResult::where('student_id', $student)->orderByDesc('ctcr')->first()->ctcr);
        $this->assertTrue(AuditLog::where('action', 'course.updated')->where('entity_id', $course->id)->exists());

        // A used course keeps its code, level, semester and type, and cannot be removed.
        $this->actingAs($this->admin())->put(route('admin.curricula.courses.update', [$cur, $course]), $course->fresh()->only(['title', 'credit_units', 'level', 'semester', 'type']) + ['code' => 'EDU 199'])->assertSessionHasErrors('code');
        $this->actingAs($this->admin())->delete(route('admin.curricula.courses.destroy', [$cur, $course]))->assertSessionHas('error');
        $this->assertNotNull($course->fresh());
        // Same code twice in one curriculum is refused.
        $this->actingAs($this->admin())->post(route('admin.curricula.courses.store', $cur), ['code' => 'edu  111', 'title' => 'Dup', 'credit_units' => 2, 'level' => 1, 'semester' => 1, 'type' => 'core'])->assertSessionHasErrors('code');
    }

    public function test_adding_a_core_course_to_an_active_curriculum_can_register_existing_students(): void
    {
        $cur = $this->curriculum('DPE 2025 Curriculum');
        $class = Student::where('curriculum_id', $cur->id)->pluck('id');
        $this->assertCount(8, $class);
        $base = ['title' => 'Digital Skills', 'credit_units' => 2, 'level' => 1, 'semester' => 2, 'type' => 'core'];

        $this->actingAs($this->admin())->post(route('admin.curricula.courses.store', $cur), $base + ['code' => 'EDU 119'])->assertSessionHas('success');
        $this->assertSame(0, CourseRegistration::where('course_id', Course::where('curriculum_id', $cur->id)->where('code', 'EDU 119')->value('id'))->count());

        $this->actingAs($this->admin())->post(route('admin.curricula.courses.store', $cur), $base + ['code' => 'EDU 120', 'register_existing' => true])->assertSessionHas('success');
        $c = Course::where('curriculum_id', $cur->id)->where('code', 'EDU 120')->first();
        $regs = CourseRegistration::where('course_id', $c->id)->get();
        $this->assertCount(8, $regs);
        $this->assertTrue($regs->every(fn ($r) => $r->academic_session_id === AcademicSession::byYear(2025)->id && $r->semester === 2));
        // Other curricula are not touched.
        $this->assertFalse(CourseRegistration::where('course_id', $c->id)->whereNotIn('student_id', $class)->exists());
    }

    public function test_only_super_admin_kasu_admin_and_curriculum_managers_can_manage_curricula(): void
    {
        $cur = $this->curriculum('DPE 2025 Curriculum');
        $course = $cur->courses()->first();
        $s2 = AcademicSession::byYear(2025);
        $student = Student::where('curriculum_id', $cur->id)->first();
        $requests = [
            ['post', route('admin.curricula.store'), ['programme_id' => $cur->programme_id, 'name' => 'Any']],
            ['post', route('admin.curricula.copy', $cur), ['name' => 'Copy X']],
            ['put', route('admin.curricula.update', $cur), ['name' => 'Renamed']],
            ['post', route('admin.curricula.status', $cur), ['status' => 'retired']],
            ['post', route('admin.curricula.courses.store', $cur), ['code' => 'Z 1', 'title' => 'Z', 'credit_units' => 1, 'level' => 1, 'semester' => 1, 'type' => 'core']],
            ['put', route('admin.curricula.courses.update', [$cur, $course]), $course->only(['code', 'title', 'credit_units', 'level', 'semester', 'type'])],
            ['delete', route('admin.curricula.courses.destroy', [$cur, $course]), []],
            ['put', route('admin.curricula.rules', $cur), ['rules' => []]],
            ['put', route('admin.intakes.save'), ['programme_id' => $cur->programme_id, 'entry_session_id' => $s2->id, 'curriculum_id' => $cur->id]],
            ['post', route('students.curriculum', $student), ['curriculum_id' => $cur->id, 'reason' => 'Not allowed']],
        ];
        foreach ([$this->crescent(), $this->officer()] as $u) {
            foreach ($requests as [$m, $url, $data]) {
                $this->actingAs($u)->{$m}($url, $data)->assertForbidden();
            }
        }
        $this->assertSame('DPE 2025 Curriculum', $cur->fresh()->name);
        $this->actingAs($this->crescent())->get(route('admin.curricula.index'))->assertForbidden();
        $this->actingAs($this->crescent())->get(route('admin.intakes.index'))->assertForbidden();

        // Viewing: KASU staff see every curriculum, schools only their own students'.
        $this->actingAs($this->officer())->get(route('admin.curricula.index'))->assertOk()->assertInertia(fn ($p) => $p->where('canManage', false));
        $this->actingAs($this->crescent())->get(route('curricula.show', $cur))->assertOk()->assertInertia(fn ($p) => $p->where('canEdit', false));
        $this->actingAs($this->crescent())->get(route('curricula.show', $this->curriculum('DIS 2024 Curriculum')))->assertForbidden();

        // The super admin ticks the duty on an officer; the officer can then manage curricula.
        $officer = $this->officer();
        $this->actingAs($this->super())->put(route('admin.users.update', $officer), $officer->only(['name', 'email', 'role']) + ['is_active' => true, 'can_manage_curriculum' => true])->assertSessionHas('success');
        $this->assertTrue($officer->fresh()->canManageCurriculum());
        $this->actingAs($officer->fresh())->put(route('admin.curricula.update', $cur), ['name' => 'DPE 2025 Curriculum', 'notes' => 'Checked'])->assertSessionHas('success');
        $this->actingAs($this->admin())->put(route('admin.curricula.update', $cur), ['name' => 'DPE 2025 Curriculum', 'notes' => 'By admin'])->assertSessionHas('success');
        $this->actingAs($this->super())->post(route('admin.curricula.store'), ['programme_id' => $cur->programme_id, 'name' => 'DPE Super Draft'])->assertRedirect();
        $this->assertSame('draft', $this->curriculum('DPE Super Draft')->status);

        // The duty cannot be given to a school user.
        $school = $this->crescent();
        $this->actingAs($this->super())->put(route('admin.users.update', $school), $school->only(['name', 'email', 'role', 'school_id']) + ['is_active' => true, 'can_manage_curriculum' => true]);
        $this->assertFalse($school->fresh()->canManageCurriculum());
    }

    public function test_overriding_a_students_curriculum_is_audit_logged_with_the_reason(): void
    {
        $student = Student::where('curriculum_id', $this->curriculum('DPE 2025 Curriculum')->id)->first();
        $target = $this->curriculum('DPE 2024 Curriculum');
        $regs = CourseRegistration::where('student_id', $student->id)->orderBy('id')->get(['id', 'course_id'])->toArray();
        $results = SemesterResult::where('student_id', $student->id)->get(['gpa', 'cgpa'])->toArray();

        $this->actingAs($this->admin())->post(route('students.curriculum', $student), ['curriculum_id' => $target->id])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin())->post(route('students.curriculum', $student), ['curriculum_id' => $target->id, 'reason' => 'Transferred from the 2024 class'])->assertSessionHas('success');
        $this->assertSame($target->id, $student->fresh()->curriculum_id);
        $log = AuditLog::where('action', 'student.curriculum_changed')->where('entity_id', $student->id)->firstOrFail();
        $this->assertSame('Transferred from the 2024 class', $log->reason);
        $this->assertSame('DPE 2025 Curriculum', $log->before['curriculum']['name']);
        $this->assertSame('DPE 2024 Curriculum', $log->after['curriculum']['name']);
        // Existing registrations and scores are untouched.
        $this->assertSame($regs, CourseRegistration::where('student_id', $student->id)->orderBy('id')->get(['id', 'course_id'])->toArray());
        $this->assertSame($results, SemesterResult::where('student_id', $student->id)->get(['gpa', 'cgpa'])->toArray());
        // The student page shows the curriculum and the change option for KASU only.
        $this->actingAs($this->admin())->get(route('students.show', $student))->assertInertia(fn ($p) => $p->where('student.curriculum.name', 'DPE 2024 Curriculum')->where('canChangeCurriculum', true));
        $this->actingAs($this->crescent())->get(route('students.show', $student))->assertInertia(fn ($p) => $p->where('canChangeCurriculum', false));
        // Another programme's curriculum is refused.
        $this->actingAs($this->admin())->post(route('students.curriculum', $student), ['curriculum_id' => $this->curriculum('DIS 2024 Curriculum')->id, 'reason' => 'Wrong programme'])->assertSessionHasErrors('curriculum_id');
    }

    public function test_class_with_two_curricula_is_grouped_and_its_broadsheet_renders_and_prints(): void
    {
        // A transferred student follows the 2024 curriculum but joins Crescent's 2025/2026 Diploma 1 class.
        $s2 = AcademicSession::byYear(2025);
        $old = $this->curriculum('DPE 2024 Curriculum');
        $st = Student::create(['reg_no' => 'KASU/IOE/CCK/2025/T001', 'school_id' => School::where('code', 'CCK')->value('id'), 'programme_id' => $this->dpe()->id,
            'entry_session_id' => $s2->id, 'curriculum_id' => $old->id, 'surname' => 'Transfer', 'other_names' => 'Student', 'dob' => '2005-05-05']);
        RegistrationService::enroll($st, $s2, 1);
        $this->assertTrue(CourseRegistration::where('student_id', $st->id)->with('course')->get()->every(fn ($r) => $r->course->curriculum_id === $old->id));

        $scope = $this->scope('CCK', 2025, 1, 1);
        // Course registration: one group per curriculum.
        $this->actingAs($this->admin())->get(route('students.electives', $scope))->assertInertia(fn ($p) => $p->has('groups', 2)
            ->where('groups.0.curriculum.name', 'DPE 2024 Curriculum')->where('groups.0.student_ids', [$st->id])
            ->where('groups.1.curriculum.name', 'DPE 2025 Curriculum')->has('groups.1.student_ids', 8));

        // Broadsheet: each course once, codes shared by both curricula labelled, "–" (null) where not registered.
        $res = $this->actingAs($this->admin())->get(route('results.index', $scope + ['view' => 'broadsheet']))->assertOk();
        $data = $res->viewData('page')['props']['result']['data'];
        $ids = collect($data['courses'])->pluck('id');
        $this->assertSame($ids->count(), $ids->unique()->count());
        $codes = collect($data['courses'])->pluck('code');
        $this->assertSame($codes->count(), $codes->unique()->count());
        $this->assertTrue($codes->contains('EDU 111 (2024)'));
        $this->assertTrue($codes->contains('EDU 111 (2025)'));
        $row = collect($data['rows'])->firstWhere('student.id', $st->id);
        $new111 = Course::where('curriculum_id', $this->curriculum('DPE 2025 Curriculum')->id)->where('code', 'EDU 111')->value('id');
        $old111 = Course::where('curriculum_id', $old->id)->where('code', 'EDU 111')->value('id');
        $this->assertNull($row['cells'][$new111]);
        $this->assertNotNull($row['cells'][$old111]);
        $this->assertSame(9, count($data['rows']));

        $this->actingAs($this->admin())->get(route('results.pdf', $scope + ['view' => 'broadsheet', 'download' => 1]))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($this->admin())->get(route('scores.broadsheet', $scope))->assertOk();
        $this->actingAs($this->admin())->get(route('results.excel', $scope + ['view' => 'broadsheet']))->assertOk();
        // The labels are display-only: stored course codes are unchanged.
        $this->assertSame('EDU 111', Course::find($old111)->code);
    }

    public function test_curriculum_screens_render(): void
    {
        $cur = $this->curriculum('DPE 2024 Curriculum');
        $this->actingAs($this->admin())->get(route('admin.curricula.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Admin/Curricula/Index')->has('programmes', 2));
        $this->actingAs($this->admin())->get(route('curricula.show', $cur))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Admin/Curricula/Edit')->has('courses', 19)->has('rules', 4)->where('inUse', true)->where('canEdit', true));
        $this->actingAs($this->admin())->get(route('admin.intakes.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Admin/Curricula/Intakes')->where('mappings.'.$this->dpe()->id.'-'.AcademicSession::byYear(2025)->id, $this->curriculum('DPE 2025 Curriculum')->id));
        $this->actingAs($this->admin())->get(route('admin.sessions.index'))->assertOk()->assertInertia(fn ($p) => $p->has('intakeOptions', 2));
    }
}

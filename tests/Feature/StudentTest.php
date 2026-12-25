<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Programme;
use App\Models\School;
use App\Models\Student;
use App\Models\UploadBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class StudentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
    }

    public function test_school_registers_a_single_student_with_reg_no_and_core_courses(): void
    {
        $p = Programme::where('code', 'DPE')->first();
        $s2 = AcademicSession::byYear(2025);
        $this->actingAs($this->crescent())->post(route('students.store'), [
            'surname' => 'Okafor', 'other_names' => 'Chidi Paul', 'sex' => 'M', 'dob' => '2005-03-04',
            'programme_id' => $p->id, 'entry_session_id' => $s2->id,
        ])->assertSessionHas('success');
        $st = Student::where('surname', 'Okafor')->firstOrFail();
        $this->assertSame('KASU/DE/DPE/CCK/25/1009', $st->matric_no);
        $this->assertSame($st->matric_no, $st->reg_no);
        // New students follow their intake's curriculum: DPE 2025 Curriculum for 2025/2026.
        $this->assertSame($this->curriculum('DPE 2025 Curriculum')->id, $st->curriculum_id);
        $cores = Course::where('curriculum_id', $st->curriculum_id)->where('level', 1)->where('type', 'core')->count();
        $this->assertSame($cores, CourseRegistration::where('student_id', $st->id)->count());
    }

    public function test_duplicate_student_in_any_school_is_rejected(): void
    {
        $existing = Student::where('school_id', School::where('code', 'UCZ')->value('id'))->first();
        $this->actingAs($this->crescent())->post(route('students.store'), [
            'surname' => $existing->surname, 'other_names' => $existing->other_names, 'dob' => $existing->dob->toDateString(),
            'programme_id' => Programme::where('code', 'DPE')->value('id'), 'entry_session_id' => AcademicSession::byYear(2025)->id,
        ])->assertSessionHasErrors('surname');
    }

    public function test_school_cannot_see_or_edit_another_schools_student(): void
    {
        $other = Student::where('school_id', School::where('code', 'UCZ')->value('id'))->first();
        $this->actingAs($this->crescent())->get(route('students.show', $other))->assertForbidden();
        $this->actingAs($this->crescent())->put(route('students.update', $other), ['surname' => 'X', 'other_names' => 'Y', 'dob' => '2000-01-01'])->assertForbidden();
    }

    public function test_excel_template_downloads_and_upload_validates_every_row(): void
    {
        $p = Programme::where('code', 'DPE')->first();
        $res = $this->actingAs($this->crescent())->get(route('students.template', ['programme_id' => $p->id]));
        $res->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        file_put_contents($tmp, $res->streamedContent());
        $book = IOFactory::load($tmp);
        $sheet = $book->getActiveSheet();
        $this->assertSame('Surname', $sheet->getCell('A5')->getValue());
        $existing = Student::first();
        $rows = [
            ['Musa', 'Adamu Bello', 'M', '2005-01-02', '0801', '', 'Kaduna', 'Igabi', '2025/2026'],
            ['Musa', 'Adamu Bello', 'M', '2005-01-02', '0801', '', 'Kaduna', 'Igabi', '2025/2026'], // duplicate in file
            [$existing->surname, $existing->other_names, 'F', $existing->dob->toDateString(), '', '', '', '', '2025/2026'], // already registered
            ['Yusuf', 'Sani', 'X', 'not a date', '', 'bad-email', '', '', '2030/2031'], // several errors
            ['Ali', 'Hassan', 'M', '2004-07-08', '', '', 'Kaduna', 'Zaria', '2024/2025'], // backlog entry session
        ];
        foreach ($rows as $i => $r) {
            foreach ($r as $j => $v) {
                $sheet->setCellValue([$j + 1, 6 + $i], $v);
            }
        }
        (new Xlsx($book))->save($tmp);

        $up = $this->actingAs($this->crescent())->post(route('students.upload'), ['programme_id' => $p->id, 'file' => new UploadedFile($tmp, 'students.xlsx', null, null, true)]);
        $up->assertOk();
        $this->assertCount(2, $up->json('rows'));
        $errors = collect($up->json('errors'))->pluck('message')->implode(' | ');
        $this->assertStringContainsString('Duplicate of row 6', $errors);
        $this->assertStringContainsString('Already registered as', $errors);
        $this->assertStringContainsString('Sex must be M or F', $errors);
        $this->assertStringContainsString('does not exist', $errors);
        $this->assertSame(0, Student::where('surname', 'Musa')->count()); // nothing saved yet

        $commit = $this->actingAs($this->crescent())->postJson(route('students.upload.commit', $up->json('batch_id')));
        $commit->assertOk()->assertJsonCount(2, 'created');
        $this->assertSame('committed', UploadBatch::find($up->json('batch_id'))->status);
        $ali = Student::where('surname', 'Ali')->first();
        $this->assertSame(2, $ali->enrollments()->count(), 'backlog student is enrolled in 2024/2025 and 2025/2026');
        // Cannot commit twice.
        $this->actingAs($this->crescent())->postJson(route('students.upload.commit', $up->json('batch_id')))->assertStatus(422);
    }

    public function test_returning_students_are_registered_with_carry_overs(): void
    {
        // Make a 2026/2027 session; the Crescent class should be offered for promotion.
        $s3 = AcademicSession::create(['name' => '2026/2027', 'start_year' => 2026, 'status' => 'open']);
        $cck = School::where('code', 'CCK')->first();
        $fail = Student::where('school_id', $cck->id)->orderBy('surname')->get()->first(fn ($s) => CourseRegistration::where('student_id', $s->id)->whereHas('score', fn ($q) => $q->where('grade', 'F'))->exists());
        $this->assertNotNull($fail, 'demo has a Crescent student who failed GSE 101');
        $res = $this->actingAs($this->crescent())->get(route('students.index', ['session_id' => $s3->id]));
        $res->assertInertia(fn ($p) => $p->has('candidates.promote', 8));

        $this->actingAs($this->crescent())->post(route('students.promote'), ['session_id' => $s3->id, 'student_ids' => [$fail->id]])->assertSessionHas('success');
        $this->assertSame(2, $fail->enrollments()->where('academic_session_id', $s3->id)->value('level'));
        $carry = CourseRegistration::where('student_id', $fail->id)->where('academic_session_id', $s3->id)->where('is_carry_over', true)->with('course')->get();
        $this->assertSame(['GSE 101'], $carry->pluck('course.code')->all());
        $this->assertSame(1, $carry->first()->semester);
    }

    public function test_electives_are_saved_and_unit_rules_warn(): void
    {
        $scope = $this->scope('CCK', 2025, 1, 2);
        $elective = Course::where('curriculum_id', $this->curriculum('DPE 2025 Curriculum')->id)->where('level', 1)->where('semester', 2)->where('type', 'elective')->first();
        $students = Student::where('school_id', $scope['school_id'])->pluck('id');
        $res = $this->actingAs($this->crescent())->get(route('students.electives', $scope));
        $res->assertInertia(fn ($p) => $p->component('Students/Electives')->has('groups', 1)->has('groups.0.electives', 1)->has('groups.0.cores', 4)->where('groups.0.curriculum.name', 'DPE 2025 Curriculum')->has('students', 8));
        // Remove the elective from the first student only: units 0 < min 2 -> warning.
        $sel = $students->map(fn ($id, $i) => ['student_id' => $id, 'course_ids' => $i === 0 ? [] : [$elective->id]])->all();
        $this->actingAs($this->crescent())->post(route('students.electives.save'), $scope + ['selections' => $sel])->assertSessionHas('error');
        $this->assertFalse(CourseRegistration::where('student_id', $students[0])->where('course_id', $elective->id)->exists());
        $this->assertTrue(CourseRegistration::where('student_id', $students[1])->where('course_id', $elective->id)->exists());
    }

    public function test_withdrawn_students_leave_score_sheets_but_keep_results(): void
    {
        $st = Student::where('school_id', School::where('code', 'CCK')->value('id'))->first();
        $this->actingAs($this->crescent())->post(route('students.status', $st), ['status' => 'withdrawn', 'reason' => 'Left the school'])->assertSessionHas('success');
        $res = $this->actingAs($this->admin())->get(route('scores.broadsheet', $this->scope('CCK', 2025, 1, 1)));
        $res->assertInertia(fn ($p) => $p->has('rows', 7));
        $this->assertGreaterThan(0, CourseRegistration::where('student_id', $st->id)->whereHas('score')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'student.status', 'entity_id' => $st->id, 'reason' => 'Left the school']);
    }

    public function test_student_detail_shows_semesters_and_plan(): void
    {
        $st = Student::where('status', 'graduated')->first();
        $this->actingAs($this->admin())->get(route('students.show', $st))
            ->assertInertia(fn ($p) => $p->component('Students/Show')->has('semesters', 4)->has('plan', 4));
    }
}

<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\CourseRegistration;
use App\Models\Programme;
use App\Models\SchoolOfficerCourse;
use App\Models\Score;
use App\Models\Student;
use App\Models\User;
use App\Services\ExcelService;
use App\Services\SchoolOfficers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** School result officers: added by the school admin, limited to their assigned courses. */
class SchoolOfficerTest extends TestCase
{
    use RefreshDatabase;

    /** Crescent College, Diploma 1 second semester 2025/2026: a draft the school may enter. */
    protected array $scope;

    protected array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
        Mail::fake();
        $this->scope = $this->scope('CCK', 2025, 1, 2);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        parent::tearDown();
        gc_collect_cycles();
    }

    protected function officer(): User
    {
        return $this->user('officer@crescent.example');
    }

    protected function dpe(): Programme
    {
        return Programme::where('code', 'DPE')->first();
    }

    /** Give the demo officer exactly these courses for 2025/2026. */
    protected function assign(array $codes): User
    {
        $o = $this->officer();
        SchoolOfficers::syncCourses($o, $this->scope['session_id'], [$this->dpe()->id => $codes], null);

        return $o->fresh();
    }

    protected function regs(string $code)
    {
        return CourseRegistration::with(['student', 'course'])->where('academic_session_id', $this->scope['session_id'])->where('semester', 2)
            ->whereHas('student', fn ($q) => $q->where('school_id', $this->scope['school_id']))
            ->whereHas('course', fn ($c) => $c->where('code', $code))->get()->sortBy(fn ($r) => $r->student->surname)->values();
    }

    protected function save(User $u, CourseRegistration $r, array $vals = ['ca' => 25, 'exam' => 40])
    {
        return $this->actingAs($u)->postJson(route('scores.save'), ['entries' => [['registration_id' => $r->id] + $vals]]);
    }

    protected function download(User $u, string $url): string
    {
        $res = $this->actingAs($u)->get($url);
        $res->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $this->tmp[] = $tmp;
        file_put_contents($tmp, $res->streamedContent());

        return $tmp;
    }

    // ---------- Managing officers ----------

    public function test_demo_officer_exists_with_two_first_semester_courses(): void
    {
        $o = $this->officer();
        $this->assertSame('school_officer', $o->role);
        $this->assertSame('CCK', $o->school->code);
        $codes = SchoolOfficerCourse::where('user_id', $o->id)->pluck('course_code');
        $this->assertCount(2, $codes);
        $cur = $this->curriculum('DPE 2025 Curriculum');
        foreach ($codes as $c) {
            $this->assertTrue($cur->courses()->where('code', $c)->where('level', 1)->where('semester', 1)->exists(), "$c is a Diploma 1 first-semester course");
        }
    }

    public function test_school_admin_adds_an_officer_with_courses_and_the_officer_must_change_password(): void
    {
        $admin = $this->crescent();
        $this->actingAs($admin)->get(route('school.officers.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('School/Officers')->has('officers', 1)->has('programmes', 1));

        $res = $this->actingAs($admin)->post(route('school.officers.store'), [
            'session_id' => $this->scope['session_id'], 'name' => 'Musa Officer', 'email' => 'musa@crescent.example', 'phone' => '0803',
            'courses' => [$this->dpe()->id => ['EDU 112', 'gse 102']],
        ]);
        $res->assertSessionHas('success')->assertSessionHas('credentials');
        $o = User::where('email', 'musa@crescent.example')->firstOrFail();
        $this->assertSame('school_officer', $o->role);
        $this->assertSame($admin->school_id, $o->school_id);
        $this->assertTrue($o->must_change_password);
        $this->assertEqualsCanonicalizing(['EDU 112', 'GSE 102'], SchoolOfficerCourse::where('user_id', $o->id)->where('academic_session_id', $this->scope['session_id'])->pluck('course_code')->all());
        $this->assertTrue(AuditLog::where('action', 'school.officer_added')->where('entity_id', $o->id)->where('user_id', $admin->id)->exists());

        // No KASU approval: the officer can sign in at once, and must choose a new password first.
        $this->actingAs($o)->get(route('dashboard'))->assertRedirect(route('password.force'));

        // A course that is not in any curriculum of the programme is refused.
        $this->actingAs($admin)->post(route('school.officers.store'), [
            'session_id' => $this->scope['session_id'], 'name' => 'Bad', 'email' => 'bad@crescent.example', 'courses' => [$this->dpe()->id => ['XYZ 999']],
        ])->assertSessionHasErrors('courses');
        $this->assertFalse(User::where('email', 'bad@crescent.example')->exists());
    }

    public function test_adding_an_officer_asks_for_the_password(): void
    {
        $this->actingAsFresh($this->crescent())->post(route('school.officers.store'), [
            'session_id' => $this->scope['session_id'], 'name' => 'X', 'email' => 'x@crescent.example',
        ])->assertSessionHasErrors('confirm_password');
        $this->assertFalse(User::where('email', 'x@crescent.example')->exists());
    }

    public function test_school_admin_edits_deactivates_and_resets_an_officer(): void
    {
        $admin = $this->crescent();
        $o = $this->officer();
        $this->actingAs($admin)->put(route('school.officers.update', $o), [
            'session_id' => $this->scope['session_id'], 'name' => 'Renamed Officer', 'email' => $o->email, 'courses' => [$this->dpe()->id => ['EDU 112']],
        ])->assertSessionHas('success');
        $this->assertSame('Renamed Officer', $o->fresh()->name);
        $this->assertSame(['EDU 112'], SchoolOfficerCourse::where('user_id', $o->id)->where('academic_session_id', $this->scope['session_id'])->pluck('course_code')->all());

        $this->actingAs($admin)->post(route('school.officers.toggle', $o))->assertSessionHas('success');
        $this->assertFalse($o->fresh()->is_active);
        $this->actingAs($admin)->post(route('school.officers.toggle', $o))->assertSessionHas('success');
        $this->assertTrue($o->fresh()->is_active);

        $old = $o->fresh()->password;
        $this->actingAs($admin)->post(route('school.officers.reset', $o))->assertSessionHas('credentials');
        $this->assertNotSame($old, $o->fresh()->password);
        $this->assertTrue($o->fresh()->must_change_password);
        $this->assertTrue(AuditLog::where('action', 'school.officer_password_reset')->where('entity_id', $o->id)->exists());
    }

    public function test_officer_cannot_manage_users(): void
    {
        $o = $this->officer();
        $this->actingAs($o)->get(route('school.officers.index'))->assertForbidden();
        $this->actingAs($o)->post(route('school.officers.store'), ['name' => 'X', 'email' => 'y@crescent.example'])->assertForbidden();
        $this->actingAs($o)->post(route('school.users.store'), ['name' => 'X', 'email' => 'z@crescent.example'])->assertForbidden();
        $this->actingAs($o)->get(route('school.profile'))->assertForbidden();
        $this->actingAs($o)->get(route('admin.users.index'))->assertForbidden();
        $this->actingAs($o)->get(route('imports.template', ['type' => 'school-officers', 'session_id' => $this->scope['session_id']]))->assertForbidden();
        $this->assertFalse(User::whereIn('email', ['y@crescent.example', 'z@crescent.example'])->exists());
    }

    public function test_another_school_admin_cannot_manage_this_schools_officers(): void
    {
        $o = $this->officer();
        $unity = $this->unity();
        $this->actingAs($unity)->get(route('school.officers.index'))->assertOk()->assertInertia(fn ($p) => $p->has('officers', 0));
        $this->actingAs($unity)->put(route('school.officers.update', $o), ['session_id' => $this->scope['session_id'], 'name' => 'Hijack', 'email' => $o->email])->assertForbidden();
        $this->actingAs($unity)->post(route('school.officers.toggle', $o))->assertForbidden();
        $this->actingAs($unity)->post(route('school.officers.reset', $o))->assertForbidden();
        $this->assertSame('Crescent Result Officer', $o->fresh()->name);
        $this->assertTrue($o->fresh()->is_active);
    }

    public function test_copy_last_sessions_assignments(): void
    {
        $o = $this->officer();
        $prev = AcademicSession::byYear(2024);
        $next = AcademicSession::create(['start_year' => 2026, 'name' => '2026/2027', 'status' => 'closed']);
        SchoolOfficers::syncCourses($o, $this->scope['session_id'], [$this->dpe()->id => ['EDU 112', 'GSE 102']], null);
        $this->actingAs($this->crescent())->post(route('school.officers.copy'), ['session_id' => $next->id])->assertSessionHas('success');
        $this->assertEqualsCanonicalizing(['EDU 112', 'GSE 102'], SchoolOfficerCourse::where('user_id', $o->id)->where('academic_session_id', $next->id)->pluck('course_code')->all());
        // 2024/2025 had none: nothing to copy.
        $this->actingAs($this->crescent())->post(route('school.officers.copy'), ['session_id' => $this->scope['session_id']])->assertSessionHas('error');
        $this->assertSame(0, SchoolOfficerCourse::where('academic_session_id', $prev->id)->count());
    }

    // ---------- Score entry ----------

    public function test_officer_saves_assigned_course_and_gets_403_for_others_on_every_score_page(): void
    {
        $o = $this->assign(['EDU 112']);
        $mine = $this->regs('EDU 112')->first();
        $other = $this->regs('EDU 114')->first();

        $this->save($o, $mine)->assertOk()->assertJson(['saved' => 1, 'errors' => []]);
        $this->assertEquals(65, $mine->fresh()->score->total);
        // Who entered it: the audit log shows the officer.
        $log = AuditLog::where('action', 'score.created')->where('entity_id', $mine->fresh()->score->id)->first();
        $this->assertSame($o->id, $log->user_id);
        $this->assertSame($o->id, $mine->fresh()->score->entered_by);

        $this->save($o, $other)->assertForbidden();
        $this->assertNull($other->fresh()->score);
        // A batch mixing both is refused as a whole.
        $this->actingAs($o)->postJson(route('scores.save'), ['entries' => [['registration_id' => $mine->id, 'ca' => 1, 'exam' => 1], ['registration_id' => $other->id, 'ca' => 1, 'exam' => 1]]])->assertForbidden();
        $this->assertEquals(65, $mine->fresh()->score->total);

        $this->actingAs($o)->get(route('scores.course', $this->scope + ['course_id' => $mine->course_id]))->assertOk()->assertInertia(fn ($p) => $p->where('courseBlocked', null));
        $this->actingAs($o)->get(route('scores.course', $this->scope + ['course_id' => $other->course_id]))->assertForbidden();
        $this->actingAs($o)->postJson(route('scores.paste'), $this->scope + ['course_id' => $other->course_id, 'text' => $other->student->reg_no."\t20\t30"])->assertForbidden();
        $this->actingAs($o)->get(route('scores.template', ['type' => 'course'] + $this->scope + ['course_id' => $other->course_id]))->assertForbidden();

        // Broadsheet and by-student: every course is shown, but only the assigned one can be edited.
        $this->actingAs($o)->get(route('scores.broadsheet', $this->scope))->assertOk()->assertInertia(fn ($p) => $p
            ->where('officer', true)
            ->where('courses', fn ($cs) => collect($cs)->firstWhere('id', $mine->course_id)['editable'] === true && collect($cs)->firstWhere('id', $other->course_id)['editable'] === false)
            ->where('rows.0.cells.'.$other->course_id.'.locked', true));
        $this->actingAs($o)->get(route('scores.student', $this->scope + ['student_id' => $mine->student_id]))->assertOk()
            ->assertInertia(fn ($p) => $p->where('rows', fn ($rows) => collect($rows)->firstWhere('course_id', $mine->course_id)['locked'] === false && collect($rows)->firstWhere('course_id', $other->course_id)['locked'] === true));
    }

    public function test_officer_excel_upload_only_for_assigned_courses(): void
    {
        $o = $this->assign(['EDU 112']);
        $mine = $this->regs('EDU 112');
        $other = $this->regs('EDU 114');

        // Per course: an unassigned course is refused outright.
        $tmp = $this->download($this->crescent(), route('scores.template', ['type' => 'course'] + $this->scope + ['course_id' => $other[0]->course_id]));
        $this->actingAs($o)->post(route('scores.upload.preview', 'course'), $this->scope + ['course_id' => $other[0]->course_id, 'file' => new UploadedFile($tmp, 'c.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertForbidden();

        // Per semester: the admin's full sheet; the officer's columns are read, the others refused per row.
        $tmp = $this->download($this->crescent(), route('scores.template', ['type' => 'semester'] + $this->scope));
        $book = IOFactory::load($tmp);
        $sheet = $book->getActiveSheet();
        $cols = [];
        foreach ($sheet->getRowIterator(4, 4)->current()->getCellIterator() as $c) {
            $cols[] = $c->getValue();
        }
        for ($row = 5; $sheet->getCell('A'.$row)->getValue(); $row++) {
            foreach ($cols as $i => $h) {
                if ($i >= 2 && $h && $sheet->getCell([$i + 1, $row])->getValue() !== 'N/A') {
                    $sheet->setCellValue([$i + 1, $row], str_ends_with($h, 'CA') ? 25 : 35);
                }
            }
        }
        (new Xlsx($book))->save($tmp);
        $res = $this->actingAs($o)->post(route('scores.upload.preview', 'semester'), $this->scope + ['file' => new UploadedFile($tmp, 's.xlsx', null, null, true)], ['Accept' => 'application/json']);
        $res->assertOk();
        $this->assertSame($mine->count(), $res->json('counts.new'));
        $this->assertTrue(collect($res->json('rows'))->every(fn ($r) => $r['course'] === 'EDU 112'));
        $this->assertTrue(collect($res->json('errors'))->contains(fn ($e) => str_contains($e['message'], 'not assigned to EDU 114')));
        $this->actingAs($o)->postJson(route('scores.upload.commit', $res->json('batch_id')))->assertJson(['saved' => $mine->count()]);
        $this->assertSame($mine->count(), $mine->filter(fn ($r) => $r->fresh()->score)->count());
        $this->assertSame(0, $other->filter(fn ($r) => $r->fresh()->score)->count());

        // The officer's own semester template has only the assigned course's columns.
        $tmp = $this->download($o, route('scores.template', ['type' => 'semester'] + $this->scope));
        $headings = array_values(array_filter(IOFactory::load($tmp)->getActiveSheet()->rangeToArray('A4:Z4')[0]));
        $this->assertSame(['Matric no', 'Name', 'EDU 112 CA', 'EDU 112 Exam'], $headings);
    }

    public function test_officer_cannot_submit_register_students_change_registration_or_request_amendments(): void
    {
        $o = $this->assign(['EDU 112']);
        $this->actingAs($o)->post(route('approvals.submit'), $this->scope)->assertForbidden();
        $student = Student::where('school_id', $this->scope['school_id'])->first();
        $this->actingAs($o)->post(route('students.store'), ['surname' => 'New', 'other_names' => 'Person', 'dob' => '2006-01-01', 'programme_id' => $this->dpe()->id, 'entry_session_id' => $this->scope['session_id']])->assertForbidden();
        $this->actingAs($o)->put(route('students.update', $student), ['surname' => 'X', 'other_names' => 'Y', 'dob' => '2000-01-01'])->assertForbidden();
        $this->actingAs($o)->post(route('students.status', $student), ['status' => 'withdrawn', 'reason' => 'x'])->assertForbidden();
        $this->actingAs($o)->post(route('students.promote'), ['session_id' => $this->scope['session_id'], 'student_ids' => [$student->id]])->assertForbidden();
        $this->actingAs($o)->post(route('students.electives.save'), $this->scope + ['selections' => []])->assertForbidden();
        $this->actingAs($o)->post(route('amendments.store'), ['registration_id' => $this->regs('EDU 112')->first()->id, 'reason' => 'A long enough reason', 'ca' => 1, 'exam' => 1])->assertForbidden();
        $this->actingAs($o)->get(route('amendments.index'))->assertForbidden();
        $this->actingAs($o)->get(route('imports.template', ['type' => 'students']))->assertForbidden();
        $this->assertNotSame('X', $student->fresh()->surname);
        $this->assertSame('active', $student->fresh()->status);

        // Viewing is allowed: students (read-only), results and broadsheets of the own school.
        $this->actingAs($o)->get(route('students.index'))->assertOk()->assertInertia(fn ($p) => $p->where('canManage', false));
        $this->actingAs($o)->get(route('approvals.index'))->assertOk()->assertInertia(fn ($p) => $p->where('canSubmit', false));
        $this->actingAs($o)->get(route('results.index', ['view' => 'broadsheet'] + $this->scope('CCK', 2025, 1, 1)))->assertOk();
        $this->actingAs($o)->get(route('results.pdf', ['view' => 'broadsheet'] + $this->scope('CCK', 2025, 1, 1)))->assertOk();
        // …but never another school's: the school in the request is replaced by the officer's own.
        $this->actingAs($o)->get(route('scores.broadsheet', $this->scope('UCZ', 2025, 2, 1)))->assertOk()
            ->assertInertia(fn ($p) => $p->where('scope.school_id', $this->scope['school_id']));
        $ucz = Student::where('school_id', $this->scope('UCZ', 2025, 2, 1)['school_id'])->first();
        $this->actingAs($o)->get(route('students.show', $ucz))->assertForbidden();
    }

    public function test_school_admin_keeps_full_powers(): void
    {
        $this->assign(['EDU 112']);
        $this->save($this->crescent(), $this->regs('EDU 114')->first())->assertOk()->assertJson(['saved' => 1]);
        $this->actingAs($this->crescent())->get(route('scores.broadsheet', $this->scope))
            ->assertInertia(fn ($p) => $p->where('officer', false)->where('courses', fn ($cs) => collect($cs)->every(fn ($c) => $c['editable'])));
    }

    // ---------- Excel import of officers ----------

    protected function officerFile(array $rows): UploadedFile
    {
        $book = ExcelService::table(['Name', 'Email', 'Phone', 'Active (Yes/No)', 'Programme code', 'Course codes (comma-separated)'], $rows, 'Sheet', ['Test upload']);
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $this->tmp[] = $path;
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'officers.xlsx', null, null, true);
    }

    protected function importPreview(User $u, UploadedFile $file)
    {
        return $this->actingAs($u)->post(route('imports.preview', ['type' => 'school-officers']), ['session_id' => $this->scope['session_id'], 'file' => $file], ['Accept' => 'application/json']);
    }

    public function test_officer_import_template_has_headings_and_dropdowns(): void
    {
        $tmp = $this->download($this->crescent(), route('imports.template', ['type' => 'school-officers', 'session_id' => $this->scope['session_id'], 'filled' => 1]));
        $book = IOFactory::load($tmp);
        $sheet = $book->getSheet(0);
        $found = null;
        foreach ($sheet->toArray(null, true, false, false) as $i => $row) {
            if (($row[0] ?? null) === 'Name') {
                $found = $i + 1;
                $this->assertSame(['Name', 'Email', 'Phone', 'Active (Yes/No)', 'Programme code', 'Course codes (comma-separated)'], array_values(array_filter($row, fn ($v) => $v !== null)));
            }
        }
        $this->assertNotNull($found);
        // Filled with the demo officer's two courses.
        $this->assertSame('officer@crescent.example', $sheet->getCell('B'.($found + 1))->getValue());
        $lists = $book->getSheetByName('Lists');
        $this->assertSame(Worksheet::SHEETSTATE_HIDDEN, $lists->getSheetState());
        $this->assertContains('DPE', collect($lists->toArray())->flatten()->map(fn ($v) => (string) $v)->all());
        $ranges = array_keys($sheet->getDataValidationCollection());
        $this->assertTrue(collect($ranges)->contains(fn ($r) => str_starts_with($r, 'E')), 'Programme code dropdown');
        $this->assertTrue(collect($ranges)->contains(fn ($r) => str_starts_with($r, 'D')), 'Active dropdown');
    }

    public function test_officer_import_saves_nothing_if_any_row_fails(): void
    {
        $admin = $this->crescent();
        $res = $this->importPreview($admin, $this->officerFile([
            ['Ada Officer', 'ada@crescent.example', '', 'Yes', 'DPE', 'EDU 112, GSE 102'],
            ['Bad Course', 'badc@crescent.example', '', 'Yes', 'DPE', 'XYZ 999'],
            ['Wrong Prog', 'wp@crescent.example', '', 'Yes', 'DIS', 'EDU 112'],
            ['Taken', 'school@unitycollege.example', '', 'Yes', 'DPE', 'EDU 112'],
        ]));
        $res->assertOk();
        $this->assertTrue($res->json('all_or_nothing'));
        $this->assertSame(['create' => 1, 'update' => 0, 'skip' => 0, 'error' => 3], $res->json('counts'));
        $messages = collect($res->json('rows'))->pluck('message')->implode(' | ');
        $this->assertStringContainsString('Course code XYZ 999 is not in any DPE curriculum', $messages);
        $this->assertStringContainsString('Programme code DIS is not run by this college', $messages);
        $this->assertStringContainsString('Email already used by another account', $messages);

        $this->actingAs($admin)->postJson(route('imports.commit', $res->json('batch_id')))->assertStatus(422);
        $this->assertFalse(User::where('email', 'ada@crescent.example')->exists());
    }

    public function test_officer_import_creates_logins_updates_courses_and_is_idempotent(): void
    {
        $admin = $this->crescent();
        $rows = [
            ['Ada Officer', 'ada@crescent.example', '0801', 'Yes', 'DPE', 'EDU 112, GSE 102'],
            ['Crescent Result Officer', 'officer@crescent.example', '', 'Yes', 'DPE', 'EDU 114'],
        ];
        $res = $this->importPreview($admin, $this->officerFile($rows));
        $this->assertSame(['create' => 1, 'update' => 1, 'skip' => 0, 'error' => 0], $res->json('counts'));
        $done = $this->actingAs($admin)->postJson(route('imports.commit', $res->json('batch_id')));
        $done->assertOk();
        $this->assertCount(1, $done->json('logins'));
        $ada = User::where('email', 'ada@crescent.example')->firstOrFail();
        $this->assertSame('school_officer', $ada->role);
        $this->assertTrue($ada->must_change_password);
        $this->assertEqualsCanonicalizing(['EDU 112', 'GSE 102'], SchoolOfficerCourse::where('user_id', $ada->id)->pluck('course_code')->all());
        $this->assertSame(['EDU 114'], SchoolOfficerCourse::where('user_id', $this->officer()->id)->where('academic_session_id', $this->scope['session_id'])->pluck('course_code')->all());
        $this->assertTrue(AuditLog::where('action', 'import.school-officers')->exists());

        // The one-time logins download works once.
        $url = $done->json('logins_url');
        $this->actingAs($admin)->get($url)->assertOk();
        $this->actingAs($admin)->get($url)->assertNotFound();

        // The same file again: nothing changes.
        $again = $this->importPreview($admin, $this->officerFile($rows));
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => 2, 'error' => 0], $again->json('counts'));
    }
}

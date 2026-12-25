<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Curriculum;
use App\Models\CurriculumIntake;
use App\Models\GradingScale;
use App\Models\Programme;
use App\Models\School;
use App\Models\SemesterResult;
use App\Models\Student;
use App\Models\UploadBatch;
use App\Models\User;
use App\Services\ExcelService;
use App\Services\Imports\Imports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshDatabase;

    /** Keeps temporary files alive until the test ends. */
    protected array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        parent::tearDown();
        gc_collect_cycles(); // spreadsheets hold circular references
    }

    // ---------- helpers ----------

    protected function template(User $user, string $type, array $params = []): Spreadsheet
    {
        $res = $this->actingAs($user)->get(route('imports.template', ['type' => $type] + $params));
        $res->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
        $this->tmp[] = $file;
        file_put_contents($file, $res->streamedContent());

        return IOFactory::load($file);
    }

    /** Header row of the template's first sheet, as [heading => row number]. */
    protected function headings(Worksheet $sheet): array
    {
        foreach ($sheet->toArray(null, true, false, false) as $i => $row) {
            if (($row[0] ?? null) !== null && ($sheet->getStyle('A'.($i + 1))->getFont()->getBold()) && $i > 0 && collect($row)->filter()->count() > 1) {
                return ['row' => $i + 1, 'headings' => array_values(array_filter($row, fn ($v) => $v !== null))];
            }
        }

        return ['row' => 0, 'headings' => []];
    }

    protected function assertTemplate(Spreadsheet $book, array $headings, array $dropdowns = []): void
    {
        $sheet = $book->getSheet(0);
        $h = $this->headings($sheet);
        $this->assertSame($headings, $h['headings']);
        $this->assertNotNull($sheet->getFreezePane(), 'The heading row is frozen');
        if (! $dropdowns) {
            return;
        }
        $lists = $book->getSheetByName('Lists');
        $this->assertNotNull($lists, 'Allowed values are on a "Lists" sheet');
        $this->assertSame(Worksheet::SHEETSTATE_HIDDEN, $lists->getSheetState());
        $validations = $sheet->getDataValidationCollection();
        foreach ($dropdowns as $heading => $values) {
            $col = array_search($heading, $h['headings'], true);
            $this->assertNotFalse($col, "Column $heading");
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col + 1);
            $dv = collect($validations)->first(fn ($v, $range) => str_starts_with($range, $letter.($h['row'] + 1).':'));
            $this->assertNotNull($dv, "Dropdown on $heading");
            $this->assertSame('list', $dv->getType());
            // The dropdown points at a Lists column holding exactly these values.
            preg_match('/^Lists!\$([A-Z]+)\$2:\$[A-Z]+\$(\d+)$/', $dv->getFormula1(), $m);
            $this->assertNotEmpty($m, 'Dropdown formula '.$dv->getFormula1());
            $got = [];
            for ($r = 2; $r <= (int) $m[2]; $r++) {
                $got[] = (string) $lists->getCell($m[1].$r)->getValue();
            }
            foreach ($values as $v) {
                $this->assertContains($v, $got, "$heading dropdown has $v");
            }
        }
    }

    protected function file(array $headings, array $rows, string $ext = 'xlsx'): UploadedFile
    {
        $book = ExcelService::table($headings, $rows, 'Sheet', ['Test upload']);
        $path = tempnam(sys_get_temp_dir(), 'imp').'.'.$ext;
        $this->tmp[] = $path;
        if ($ext === 'csv') {
            (new \PhpOffice\PhpSpreadsheet\Writer\Csv($book))->save($path);
        } else {
            (new Xlsx($book))->save($path);
        }

        return new UploadedFile($path, 'upload.'.$ext, null, null, true);
    }

    /** Upload a filled template back (what users do after editing the downloaded file). */
    protected function fileFromBook(Spreadsheet $book): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $this->tmp[] = $path;
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'filled.xlsx', null, null, true);
    }

    protected function preview(User $user, string $type, UploadedFile $file, array $params = [])
    {
        return $this->actingAs($user)->post(route('imports.preview', ['type' => $type]), $params + ['file' => $file], ['Accept' => 'application/json']);
    }

    protected function commit(User $user, int $batchId)
    {
        return $this->actingAs($user)->postJson(route('imports.commit', $batchId));
    }

    protected function actions($res): array
    {
        return collect($res->json('rows'))->mapWithKeys(fn ($r) => [$r['line'] => $r['action']])->all();
    }

    protected function messages($res): array
    {
        return collect($res->json('rows'))->where('action', 'error')->pluck('message')->all();
    }

    protected function officer(): User
    {
        return $this->user('officer@kasu.edu.ng');
    }

    // ---------- Schools ----------

    public const SCHOOL_HEADINGS = ['College name', 'Short name', 'College code', 'Address', 'LGA', 'State', 'College email', 'Phone', 'Programme codes (comma-separated)', 'Allow extra users (Yes/No)', 'First admin name', 'First admin email'];

    public function test_schools_import_creates_schools_with_logins_and_updates_existing(): void
    {
        Mail::fake();
        $book = $this->template($this->admin(), 'schools');
        $this->assertTemplate($book, self::SCHOOL_HEADINGS, ['Allow extra users (Yes/No)' => ['Yes', 'No']]);
        $this->assertContains('DPE', array_column($book->getSheetByName('Lists')->toArray(), 1), 'Programme codes are listed for reference');

        $rows = [
            ['New Hope College', 'New Hope', 'NHC', '1 Road', 'Zaria', 'Kaduna', 'info@newhope.example', '0803', 'DPE, DIS', 'Yes', 'Hope Admin', 'hope.admin@newhope.example'],
            ['Unity College of Education, Zaria (renamed)', 'Unity College', 'UCZ', '12 Sokoto Road, Zaria', 'Zaria', 'Kaduna', 'info@unitycollege.example', '08030000001', 'DPE', 'No', '', ''],
            ['Bad Programme College', '', 'BPC', '', '', '', 'bpc@example.com', '', 'DPX', 'No', 'X', 'x@bpc.example'],
            ['Taken Email College', '', 'TEC', '', '', '', 'tec@example.com', '', 'DPE', 'No', 'Y', 'admin@kasu.edu.ng'],
            ['Duplicate', '', 'NHC', '', '', '', 'dup@example.com', '', 'DPE', 'No', 'Z', 'z@dup.example'],
        ];
        $res = $this->preview($this->admin(), 'schools', $this->file(self::SCHOOL_HEADINGS, $rows));
        $res->assertOk();
        $this->assertSame(['create' => 1, 'update' => 1, 'skip' => 0, 'error' => 3], $res->json('counts'));
        $msgs = implode(' | ', $this->messages($res));
        $this->assertStringContainsString('Programme code DPX does not exist', $msgs);
        $this->assertStringContainsString('Email already used by another account', $msgs);
        $this->assertStringContainsString('Duplicate of row 4', $msgs, $msgs);
        // Nothing is saved before confirming.
        $this->assertNull(School::where('code', 'NHC')->first());
        $this->assertStringNotContainsString('renamed', School::where('code', 'UCZ')->value('name'));

        $done = $this->commit($this->admin(), $res->json('batch_id'))->assertOk();
        $nhc = School::where('code', 'NHC')->firstOrFail();
        $this->assertEqualsCanonicalizing(['DPE', 'DIS'], $nhc->programmes->pluck('code')->all());
        $this->assertTrue((bool) $nhc->allow_extra_users);
        $this->assertStringContainsString('renamed', School::where('code', 'UCZ')->value('name'));
        $admin = User::where('email', 'hope.admin@newhope.example')->firstOrFail();
        $this->assertTrue($admin->must_change_password);
        $this->assertSame($nhc->id, $admin->school_id);
        Mail::assertSentCount(0); // raw mails are not mailables; checked below via logins instead
        $this->assertCount(1, $done->json('logins'));
        $this->assertSame('hope.admin@newhope.example', $done->json('logins.0.email'));
        $this->assertNotNull($done->json('logins_url'));
        $this->assertSame('committed', UploadBatch::find($res->json('batch_id'))->status);
        $this->assertTrue(AuditLog::where('action', 'import.schools')->exists());
        // The temporary password is not stored anywhere readable.
        $password = $done->json('logins.0.password');
        $this->assertStringNotContainsString($password, json_encode(UploadBatch::find($res->json('batch_id'))->toArray()));
        $this->assertStringNotContainsString($password, AuditLog::all()->toJson());

        // The new login must change its password at first login.
        $this->post('/logout');
        $this->post('/login', ['email' => 'hope.admin@newhope.example', 'password' => $password]);
        $this->assertAuthenticatedAs($admin);
        $this->get(route('dashboard'))->assertRedirect(route('password.force'));

        // The same file again: nothing changes.
        $again = $this->preview($this->admin(), 'schools', $this->file(self::SCHOOL_HEADINGS, array_slice($rows, 0, 2)));
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => 2, 'error' => 0], $again->json('counts'));
    }

    public function test_logins_download_works_once_then_404s_and_only_for_its_owner(): void
    {
        $res = $this->preview($this->admin(), 'schools', $this->file(self::SCHOOL_HEADINGS, [
            ['Once College', '', 'ONC', '', '', '', 'once@example.com', '', 'DPE', 'No', 'Once Admin', 'once.admin@example.com'],
        ]));
        $url = $this->commit($this->admin(), $res->json('batch_id'))->json('logins_url');
        $this->actingAs($this->admin2())->get($url)->assertNotFound(); // another admin cannot use it
        $dl = $this->actingAs($this->admin())->get($url);
        $dl->assertOk();
        $this->assertStringContainsString('no-store', $dl->headers->get('Cache-Control'));
        $file = tempnam(sys_get_temp_dir(), 'lg').'.xlsx';
        $this->tmp[] = $file;
        file_put_contents($file, $dl->streamedContent());
        $text = json_encode(IOFactory::load($file)->getActiveSheet()->toArray());
        $this->assertStringContainsString('once.admin@example.com', $text);
        $this->actingAs($this->admin())->get($url)->assertNotFound();
    }

    public function test_logins_download_expires_after_ten_minutes(): void
    {
        $res = $this->preview($this->admin(), 'programmes', $this->file(['Programme code', 'Programme name'], [['DZZ', 'Z']]));
        $this->commit($this->admin(), $res->json('batch_id'));
        $token = Imports::rememberLogins($this->admin(), [['name' => 'A', 'email' => 'a@x.example', 'password' => 'Secret123456', 'for' => 'X']]);
        $this->travel(11)->minutes();
        $this->actingAs($this->admin())->get(route('imports.logins', $token))->assertNotFound();
    }

    public function test_school_and_officer_cannot_import_schools(): void
    {
        $this->actingAs($this->unity())->get(route('imports.template', 'schools'))->assertForbidden();
        $this->preview($this->officer(), 'schools', $this->file(self::SCHOOL_HEADINGS, [['A', '', 'AAA', '', '', '', 'a@a.example', '', 'DPE', 'No', 'A', 'a1@a.example']]))->assertForbidden();
    }

    // ---------- Programmes ----------

    public function test_programmes_import(): void
    {
        $this->assertTemplate($this->template($this->admin(), 'programmes'), ['Programme code', 'Programme name']);
        $rows = [['dce', 'Diploma in Computer Education'], ['DPE', 'Diploma in Education (Primary Education Studies) – revised'], ['D-X', 'Bad code'], ['DIS', 'Diploma in Education (Islamic Studies)']];
        $res = $this->preview($this->admin(), 'programmes', $this->file(['Programme code', 'Programme name'], $rows))->assertOk();
        $this->assertSame([4 => 'create', 5 => 'update', 6 => 'error', 7 => 'skip'], $this->actions($res));
        $this->assertNull(Programme::where('code', 'DCE')->first());
        $this->commit($this->admin(), $res->json('batch_id'))->assertOk();
        $this->assertSame('Diploma in Computer Education', Programme::where('code', 'DCE')->value('name'));
        $this->assertStringContainsString('revised', Programme::where('code', 'DPE')->value('name'));
        $again = $this->preview($this->admin(), 'programmes', $this->file(['Programme code', 'Programme name'], [$rows[0], $rows[1], $rows[3]]));
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => 3, 'error' => 0], $again->json('counts'));
        $this->preview($this->unity(), 'programmes', $this->file(['Programme code', 'Programme name'], $rows))->assertForbidden();
        $this->preview($this->officer(), 'programmes', $this->file(['Programme code', 'Programme name'], $rows))->assertForbidden();
    }

    public function test_csv_upload_and_example_row_is_ignored(): void
    {
        $res = $this->preview($this->admin(), 'programmes', $this->file(['Programme code', 'Programme name'], [['DXX', 'Diploma in Example Studies'], ['DCV', 'Diploma from CSV']], 'csv'))->assertOk();
        $this->assertSame(['create' => 1, 'update' => 0, 'skip' => 0, 'error' => 0], $res->json('counts'));
        // A file with the wrong headings is refused as a whole.
        $this->preview($this->admin(), 'programmes', $this->file(['Code', 'Name'], [['DCV', 'x']]))->assertStatus(422)->assertJsonFragment(['message' => 'The heading "Programme code" was not found. Use the downloaded template and keep its headings.']);
        // Other file types are refused.
        $txt = UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf');
        $this->preview($this->admin(), 'programmes', $txt)->assertStatus(422);
    }

    // ---------- Courses ----------

    public const COURSE_HEADINGS = ['Course code', 'Course title', 'Credit units', 'Level (1/2)', 'Semester (1/2)', 'Type (core/elective)'];

    public function test_courses_template_and_current_list(): void
    {
        $cur = $this->curriculum('DPE 2025 Curriculum');
        $this->assertTemplate($this->template($this->admin(), 'courses', ['curriculum_id' => $cur->id]), self::COURSE_HEADINGS, [
            'Level (1/2)' => ['1', '2'], 'Semester (1/2)' => ['1', '2'], 'Type (core/elective)' => ['core', 'elective'],
        ]);
        $filled = $this->template($this->admin(), 'courses', ['curriculum_id' => $cur->id, 'filled' => 1]);
        $text = json_encode($filled->getSheet(0)->toArray());
        $this->assertStringContainsString('PES 217', $text);
        // Uploading the current list unchanged changes nothing.
        $res = $this->preview($this->admin(), 'courses', $this->fileFromBook($filled), ['curriculum_id' => $cur->id])->assertOk();
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => $cur->courses()->count(), 'error' => 0], $res->json('counts'), json_encode($res->json('rows')));
    }

    public function test_courses_import_adds_updates_recalculates_and_protects_used_courses(): void
    {
        $cur = $this->curriculum('DPE 2024 Curriculum');
        $edu111 = Course::where(['curriculum_id' => $cur->id, 'code' => 'EDU 111'])->first();
        $student = CourseRegistration::where('course_id', $edu111->id)->first()->student_id;
        $before = SemesterResult::where('student_id', $student)->orderBy('id')->get(['gpa', 'cgpa'])->toArray();
        $rows = [
            ['EDU 111', 'Introduction to Education', 4, 1, 1, 'core'],     // credit units 2 → 4: recalculates
            ['EDU 113', 'Child Development', 3, 2, 1, 'core'],              // level change on a used course: refused
            ['edu  199', 'New Course', 2, 1, 2, 'Elective'],                  // new
            ['EDU 198', 'Bad', 20, 3, 1, 'other'],                            // invalid values
        ];
        $res = $this->preview($this->admin(), 'courses', $this->file(self::COURSE_HEADINGS, $rows), ['curriculum_id' => $cur->id])->assertOk();
        $this->assertTrue($res->json('needs_password'));
        $this->assertSame(['create' => 1, 'update' => 1, 'skip' => 0, 'error' => 2], $res->json('counts'));
        $msgs = implode(' | ', $this->messages($res));
        $this->assertStringContainsString('only its title and credit units can change', $msgs);
        $this->assertStringContainsString('Level must be 1 or 2', $msgs);
        $this->assertStringContainsString('Type must be core or elective', $msgs);
        $update = collect($res->json('rows'))->firstWhere('action', 'update');
        $this->assertStringContainsString('GPA and CGPA will be recalculated', $update['warnings'][0]);
        $this->assertSame(2, (int) $edu111->fresh()->credit_units);

        $this->commit($this->admin(), $res->json('batch_id'))->assertOk();
        $this->assertSame(4, (int) $edu111->fresh()->credit_units);
        $this->assertSame('elective', Course::where(['curriculum_id' => $cur->id, 'code' => 'EDU 199'])->value('type'));
        $this->assertSame(1, (int) Course::where(['curriculum_id' => $cur->id, 'code' => 'EDU 113'])->value('level'));
        $this->assertNotEquals($before, SemesterResult::where('student_id', $student)->orderBy('id')->get(['gpa', 'cgpa'])->toArray(), 'GPA/CGPA recalculated');
        $this->assertTrue(AuditLog::where('action', 'course.updated')->where('entity_id', $edu111->id)->exists());
    }

    public function test_courses_remove_missing_lists_removals_and_refuses_used_ones(): void
    {
        $cur = $this->curriculum('DPE 2025 Curriculum');
        $unused = Course::where(['curriculum_id' => $cur->id, 'code' => 'PES 217'])->first();
        $used = Course::where(['curriculum_id' => $cur->id, 'code' => 'EDU 111'])->first();
        $this->assertTrue($used->registrations()->exists());
        $keep = $cur->courses()->whereNotIn('id', [$unused->id, $used->id])->get()
            ->map(fn ($c) => [$c->code, $c->title, $c->credit_units, $c->level, $c->semester, $c->type])->all();

        $res = $this->preview($this->admin(), 'courses', $this->file(self::COURSE_HEADINGS, $keep), ['curriculum_id' => $cur->id, 'remove_missing' => 1])->assertOk();
        $removals = collect($res->json('extras.removals'))->keyBy('code');
        $this->assertNull($removals['PES 217']['blocked']);
        $this->assertNotNull($removals['EDU 111']['blocked']);
        $this->assertNotNull($unused->fresh(), 'nothing removed before saving');

        $this->commit($this->admin(), $res->json('batch_id'))->assertOk()->assertJsonFragment(['message' => '0 created, 0 updated, '.count($keep).' unchanged. 1 course removed from DPE 2025 Curriculum.']);
        $this->assertNull($unused->fresh());
        $this->assertNotNull($used->fresh());

        // Without the option, nothing is removed.
        $res = $this->preview($this->admin(), 'courses', $this->file(self::COURSE_HEADINGS, array_slice($keep, 0, 2)), ['curriculum_id' => $cur->id]);
        $this->assertSame([], $res->json('extras'));
    }

    public function test_courses_import_permissions_and_password_confirmation(): void
    {
        $cur = $this->curriculum('DPE 2025 Curriculum');
        $file = fn () => $this->file(self::COURSE_HEADINGS, [['EDU 197', 'X', 2, 1, 1, 'core']]);
        $this->actingAs($this->unity())->get(route('imports.template', ['type' => 'courses', 'curriculum_id' => $cur->id]))->assertForbidden();
        $this->preview($this->officer(), 'courses', $file(), ['curriculum_id' => $cur->id])->assertForbidden();
        $this->officer()->forceFill(['can_manage_curriculum' => true])->save();
        $res = $this->preview($this->officer()->fresh(), 'courses', $file(), ['curriculum_id' => $cur->id])->assertOk();

        // Saving asks for the password again when it was not confirmed in the last 15 minutes.
        $this->withSession(['auth.password_confirmed_at' => time() - 3600]);
        $this->actingAsFresh($this->officer()->fresh())->withSession([\App\Http\Controllers\Auth\TwoFactorController::SESSION_KEY => true])
            ->postJson(route('imports.commit', $res->json('batch_id')))->assertStatus(423)->assertJson(['confirm_password' => true]);
        $this->assertFalse(Course::where('code', 'EDU 197')->exists());
        $this->commit($this->officer()->fresh(), $res->json('batch_id'))->assertOk();
        $this->assertTrue(Course::where(['curriculum_id' => $cur->id, 'code' => 'EDU 197'])->exists());
        // A batch can be saved only once, and only by its uploader.
        $this->commit($this->officer()->fresh(), $res->json('batch_id'))->assertStatus(422);
        $this->commit($this->admin(), $res->json('batch_id'))->assertForbidden();
    }

    // ---------- Intake mapping ----------

    public function test_intake_mapping_import(): void
    {
        $book = $this->template($this->admin(), 'intakes');
        $this->assertTemplate($book, ['Programme code', 'Intake session', 'Curriculum name'], [
            'Programme code' => ['DPE', 'DIS'], 'Intake session' => ['2025/2026'], 'Curriculum name' => ['DPE 2025 Curriculum'],
        ]);
        $s3 = AcademicSession::firstOrCreate(['name' => '2026/2027'], ['start_year' => 2026, 'end_year' => 2027, 'status' => 'upcoming']);
        $draft = Curriculum::create(['programme_id' => Programme::where('code', 'DPE')->value('id'), 'name' => 'DPE Draft', 'status' => 'draft']);
        $rows = [
            ['DPE', '2026/2027', 'DPE 2025 Curriculum'],
            ['DPE', '2025/2026', 'DPE 2025 Curriculum'],
            ['DPX', '2026/2027', 'DPE 2025 Curriculum'],
            ['DIS', '2026/2027', 'DPE 2025 Curriculum'],
            ['DPE', '2030/2031', 'DPE 2025 Curriculum'],
            ['DPE', '2026/2027', 'DPE 2024 Curriculum'],
            ['DPE', '2024/2025', 'DPE Draft'],
        ];
        $res = $this->preview($this->admin(), 'intakes', $this->file(['Programme code', 'Intake session', 'Curriculum name'], $rows))->assertOk();
        $this->assertSame(['create' => 1, 'update' => 0, 'skip' => 1, 'error' => 5], $res->json('counts'));
        $msgs = implode(' | ', $this->messages($res));
        $this->assertStringContainsString('Programme code DPX does not exist', $msgs);
        $this->assertStringContainsString('does not exist for DIS', $msgs);
        $this->assertStringContainsString('Session 2030/2031 does not exist', $msgs);
        $this->assertStringContainsString('Duplicate of row 4', $msgs, $msgs);
        $this->assertStringContainsString('Only an active curriculum can be mapped', $msgs);
        $this->commit($this->admin(), $res->json('batch_id'))->assertOk();
        $this->assertSame($this->curriculum('DPE 2025 Curriculum')->id, CurriculumIntake::where(['entry_session_id' => $s3->id])->value('curriculum_id'));
        $this->assertTrue(AuditLog::where('action', 'intake.mapped')->exists());
        $this->preview($this->unity(), 'intakes', $this->file(['Programme code', 'Intake session', 'Curriculum name'], $rows))->assertForbidden();
        $this->preview($this->officer(), 'intakes', $this->file(['Programme code', 'Intake session', 'Curriculum name'], $rows))->assertForbidden();
    }

    // ---------- KASU staff users ----------

    public const STAFF_HEADINGS = ['Name', 'Email', 'Phone', 'Role', 'Active (Yes/No)', 'Officer colleges (college codes, comma-separated)', 'Officer courses (course codes, comma-separated)'];

    public function test_staff_import_creates_and_updates_users_with_duties(): void
    {
        $this->assertTemplate($this->template($this->super(), 'staff'), self::STAFF_HEADINGS, [
            'Role' => ['Super admin', 'KASU result admin', 'KASU result officer'], 'Active (Yes/No)' => ['Yes', 'No'],
        ]);
        $rows = [
            ['New Officer', 'new.officer@kasu.edu.ng', '0803', 'KASU result officer', 'Yes', 'UCZ', 'EDU 111'],
            ['Result Officer', 'officer@kasu.edu.ng', '', 'KASU result officer', 'No', 'CCK', ''],
            ['School Person', 'school@unitycollege.example', '', 'KASU result admin', 'Yes', '', ''],
            ['Bad Role', 'bad.role@kasu.edu.ng', '', 'Boss', 'Yes', 'XXX', 'ZZZ 999'],
        ];
        $res = $this->preview($this->super(), 'staff', $this->file(self::STAFF_HEADINGS, $rows))->assertOk();
        $this->assertSame(['create' => 1, 'update' => 1, 'skip' => 0, 'error' => 2], $res->json('counts'));
        $msgs = implode(' | ', $this->messages($res));
        $this->assertStringContainsString('Email already used by a college account', $msgs);
        $this->assertStringContainsString('Role must be one of', $msgs);
        $this->assertStringContainsString('College code XXX does not exist', $msgs);
        $this->assertStringContainsString('Course code ZZZ 999 does not exist', $msgs);

        $done = $this->commit($this->super(), $res->json('batch_id'))->assertOk();
        $new = User::where('email', 'new.officer@kasu.edu.ng')->firstOrFail();
        $this->assertSame('kasu_officer', $new->role);
        $this->assertTrue($new->must_change_password);
        $this->assertSame(School::where('code', 'UCZ')->value('id'), $new->assignments->whereNotNull('school_id')->first()->school_id);
        $this->assertTrue($new->assignments->whereNotNull('course_id')->isNotEmpty());
        $officer = $this->officer();
        $this->assertFalse($officer->is_active);
        $this->assertSame([School::where('code', 'CCK')->value('id')], $officer->assignments->pluck('school_id')->filter()->values()->all());
        $this->assertSame('new.officer@kasu.edu.ng', $done->json('logins.0.email'));

        $again = $this->preview($this->super(), 'staff', $this->file(self::STAFF_HEADINGS, array_slice($rows, 0, 2)));
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => 2, 'error' => 0], $again->json('counts'));
    }

    public function test_staff_import_is_super_admin_only_and_protects_own_account(): void
    {
        $file = fn () => $this->file(self::STAFF_HEADINGS, [['X', 'x@kasu.edu.ng', '', 'KASU result admin', 'Yes', '', '']]);
        $this->preview($this->admin(), 'staff', $file())->assertForbidden();
        $this->preview($this->unity(), 'staff', $file())->assertForbidden();
        $this->actingAs($this->admin())->get(route('imports.template', 'staff'))->assertForbidden();
        $res = $this->preview($this->super(), 'staff', $this->file(self::STAFF_HEADINGS, [['Super', 'superadmin@kasu.edu.ng', '', 'KASU result admin', 'Yes', '', '']]));
        $this->assertStringContainsString('cannot change your own role', $this->messages($res)[0]);
    }

    // ---------- School users ----------

    public function test_school_users_import_needs_extra_users_allowed(): void
    {
        $file = fn ($rows) => $this->file(['Name', 'Email', 'Phone'], $rows);
        School::where('code', 'UCZ')->update(['allow_extra_users' => false]);
        $this->preview($this->unity(), 'school-users', $file([['A', 'a@unity.example', '']]))->assertForbidden();
        $this->actingAs($this->unity())->get(route('imports.template', 'school-users'))->assertForbidden();
        School::where('code', 'UCZ')->update(['allow_extra_users' => true]);
        $this->assertTemplate($this->template($this->unity(), 'school-users'), ['Name', 'Email', 'Phone']);
        $rows = [['Exam Officer', 'exam@unity.example', '0803'], ['Unity Desk Renamed', 'school@unitycollege.example', ''], ['Other', 'school@crescent.example', ''], ['Bad', 'not-an-email', '']];
        $res = $this->preview($this->unity(), 'school-users', $file($rows))->assertOk();
        $this->assertSame(['create' => 1, 'update' => 1, 'skip' => 0, 'error' => 2], $res->json('counts'));
        $this->assertContains('Email already used by another account', $this->messages($res));
        $done = $this->commit($this->unity(), $res->json('batch_id'))->assertOk();
        $u = User::where('email', 'exam@unity.example')->firstOrFail();
        $this->assertSame($this->unity()->school_id, $u->school_id);
        $this->assertSame('school_admin', $u->role);
        $this->assertTrue($u->must_change_password);
        $this->assertSame('Unity Desk Renamed', $this->unity()->name);
        $this->assertNotNull($done->json('logins_url'));
        $this->preview($this->admin(), 'school-users', $file($rows))->assertForbidden();
        $again = $this->preview($this->unity(), 'school-users', $file(array_slice($rows, 0, 2)));
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => 2, 'error' => 0], $again->json('counts'));
    }

    // ---------- Electives ----------

    public function test_electives_template_is_prefilled_and_import_follows_screen_rules(): void
    {
        // Crescent's 2025 intake, Diploma 1 Second Semester: PES 116 registered, no scores yet.
        $scope = $this->scope('CCK', 2025, 1, 2);
        $book = $this->template($this->crescent(), 'electives', $scope);
        $this->assertTemplate($book, array_merge(['Matric no', 'Name'], ['PES 116']), ['PES 116' => ['Yes', 'No', 'N/A']]);
        $sheet = json_encode($book->getSheet(0)->toArray(), JSON_UNESCAPED_SLASHES);
        $students = Student::where('school_id', $scope['school_id'])->orderBy('reg_no')->get();
        $this->assertStringContainsString($students[0]->reg_no, $sheet);
        $this->assertStringContainsString('"Yes"', $sheet);

        // Unchanged template → nothing to do.
        $res = $this->preview($this->crescent(), 'electives', $this->fileFromBook($book), $scope)->assertOk();
        $this->assertSame(0, $res->json('counts.update') + $res->json('counts.create') + $res->json('counts.error'));

        $pes116 = Course::where(['curriculum_id' => $students[0]->curriculum_id, 'code' => 'PES 116'])->first();
        $rows = [[$students[0]->reg_no, '', 'No'], ['NOT/A/REG', '', 'Yes'], [$students[1]->reg_no, '', 'Maybe']];
        $res = $this->preview($this->crescent(), 'electives', $this->file(['Reg no', 'Name', 'PES 116'], $rows), $scope)->assertOk();
        $this->assertSame(['create' => 0, 'update' => 1, 'skip' => 0, 'error' => 2], $res->json('counts'));
        $upd = collect($res->json('rows'))->firstWhere('action', 'update');
        $this->assertSame([['field' => 'PES 116', 'old' => 'Yes', 'new' => 'No']], $upd['changes']);
        $this->assertStringContainsString('allows 2–4', $upd['warnings'][0]);
        $this->assertTrue(CourseRegistration::where(['student_id' => $students[0]->id, 'course_id' => $pes116->id])->exists());
        $this->commit($this->crescent(), $res->json('batch_id'))->assertOk();
        $this->assertFalse(CourseRegistration::where(['student_id' => $students[0]->id, 'course_id' => $pes116->id])->exists());
        // Another school cannot touch this class.
        $this->preview($this->unity(), 'electives', $this->file(['Reg no', 'Name', 'PES 116'], $rows), $scope)->assertOk()
            ->assertJsonPath('counts.update', 0); // the school is forced to the user's own; these reg nos are not in Unity's class
        $this->preview($this->officer(), 'electives', $this->file(['Reg no', 'Name', 'PES 116'], $rows), $scope)->assertForbidden();
    }

    public function test_electives_with_scores_stay_and_other_curriculum_electives_are_refused(): void
    {
        // Unity's 2024 intake, Diploma 2 First Semester (2025/2026): PES 215 is scored; PES 217 is only in the 2025 curriculum.
        $scope = $this->scope('UCZ', 2025, 2, 1);
        $st = Student::where('school_id', $scope['school_id'])->orderBy('reg_no')->first();
        // One student of the class follows the 2025 curriculum (e.g. a transfer), so PES 217 is a column.
        Student::where('school_id', $scope['school_id'])->orderByDesc('reg_no')->first()->update(['curriculum_id' => $this->curriculum('DPE 2025 Curriculum')->id]);
        $res = $this->preview($this->admin(), 'electives', $this->file(['Reg no', 'Name', 'PES 215', 'PES 217'], [[$st->reg_no, '', 'No', 'Yes']]), $scope)->assertOk();
        $this->assertStringContainsString('PES 217 is not offered in DPE 2024 Curriculum', $this->messages($res)[0] ?? json_encode($res->json()));
        $res = $this->preview($this->admin(), 'electives', $this->file(['Reg no', 'Name', 'PES 215'], [[$st->reg_no, '', 'No']]), $scope)->assertOk();
        $row = $res->json('rows.0');
        $this->assertSame('skip', $row['action']);
        $this->assertStringContainsString('PES 215 already has scores, so it stays registered', $row['warnings'][0]);
    }

    // ---------- Student details ----------

    public const STUDENT_HEADINGS = ['Matric no', 'Surname', 'Other names', 'Sex (M/F)', 'Date of birth (YYYY-MM-DD)', 'Phone', 'Email', 'State', 'LGA'];

    public function test_student_details_update_changes_only_edited_fields(): void
    {
        $book = $this->template($this->unity(), 'students');
        $this->assertTemplate($book, self::STUDENT_HEADINGS, ['Sex (M/F)' => ['M', 'F']]);
        $mine = Student::where('school_id', $this->unity()->school_id)->orderBy('reg_no')->get();
        $this->assertStringContainsString($mine[0]->reg_no, json_encode($book->getSheet(0)->toArray(), JSON_UNESCAPED_SLASHES));
        $this->assertStringNotContainsString(Student::where('school_id', $this->crescent()->school_id)->value('reg_no'), json_encode($book->getSheet(0)->toArray(), JSON_UNESCAPED_SLASHES));

        // The downloaded sheet, uploaded unchanged: everything unchanged.
        $res = $this->preview($this->unity(), 'students', $this->fileFromBook($book))->assertOk();
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => $mine->count(), 'error' => 0], $res->json('counts'));

        $a = $mine[0];
        $b = $mine[1];
        $other = Student::where('school_id', $this->crescent()->school_id)->first();
        $row = fn ($s, array $patch = []) => array_values(array_merge([
            'reg_no' => $s->reg_no, 'surname' => $s->surname, 'other_names' => $s->other_names, 'sex' => $s->sex, 'dob' => $s->dob->format('Y-m-d'),
            'phone' => $s->phone, 'email' => $s->email, 'state' => $s->state, 'lga' => $s->lga,
        ], $patch));
        $rows = [
            $row($a, ['phone' => '08099999999', 'email' => 'aisha@example.com']),
            $row($b, ['surname' => $a->surname, 'other_names' => $a->other_names, 'dob' => $a->dob->format('Y-m-d')]), // duplicate person
            $row($other, ['phone' => '0801']),                                       // another school's student
            $row($b, ['sex' => 'X', 'dob' => '31/02/2004']),
        ];
        $res = $this->preview($this->unity(), 'students', $this->file(self::STUDENT_HEADINGS, $rows))->assertOk();
        $this->assertSame(['create' => 0, 'update' => 1, 'skip' => 0, 'error' => 3], $res->json('counts'));
        $msgs = implode(' | ', $this->messages($res));
        $this->assertStringContainsString('Another student has the same name and date of birth: '.$a->reg_no, $msgs);
        $this->assertStringContainsString('is not a student of this college', $msgs);
        $this->assertStringContainsString('Sex must be M or F', $msgs);
        $this->assertStringContainsString('Date of birth must look like 2004-05-12', $msgs);
        $upd = collect($res->json('rows'))->firstWhere('action', 'update');
        $this->assertEqualsCanonicalizing(['Phone', 'Email'], array_column($upd['changes'], 'field'));
        $regNo = $a->reg_no;
        $this->commit($this->unity(), $res->json('batch_id'))->assertOk();
        $a->refresh();
        $this->assertSame('08099999999', $a->phone);
        $this->assertSame($regNo, $a->reg_no);
        $log = AuditLog::where('action', 'student.updated')->where('entity_id', $a->id)->latest('id')->first();
        $this->assertEqualsCanonicalizing(['phone', 'email', 'via'], array_keys($log->after));
        $this->preview($this->officer(), 'students', $this->file(self::STUDENT_HEADINGS, $rows), ['school_id' => $a->school_id])->assertForbidden();
    }

    // ---------- Grading bands ----------

    public function test_grading_import_checks_the_whole_scale_and_regrades(): void
    {
        $s = AcademicSession::byYear(2025);
        $book = $this->template($this->admin(), 'grading', ['session_id' => $s->id]);
        $this->assertTemplate($book, ['Min score', 'Max score', 'Grade', 'Grade point']);
        $headings = ['Min score', 'Max score', 'Grade', 'Grade point'];

        // Overlap: nothing can be saved.
        $res = $this->preview($this->admin(), 'grading', $this->file($headings, [[70, 100, 'A', 5], [60, 75, 'B', 4], [0, 59.99, 'F', 0]]), ['session_id' => $s->id])->assertOk();
        $this->assertSame(3, $res->json('counts.error'), json_encode($res->json()));
        $this->assertStringContainsString('Bands overlap', $res->json('extras.scale_error'));
        // Not covering 0–100.
        $res = $this->preview($this->admin(), 'grading', $this->file($headings, [[70, 100, 'A', 5], [10, 69.99, 'F', 0]]), ['session_id' => $s->id]);
        $this->assertStringContainsString('cover every score from 0 to 100', $res->json('extras.scale_error'));

        $res = $this->preview($this->admin(), 'grading', $this->file($headings, [[75, 100, 'A', 5], [0, 74.99, 'F', 0]]), ['session_id' => $s->id])->assertOk();
        $this->assertSame(0, $res->json('counts.error'));
        $this->assertEqualsCanonicalizing(['B', 'C', 'D', 'E'], $res->json('extras.removed_grades'));
        $this->assertSame(0, GradingScale::where('academic_session_id', $s->id)->where('min_score', 75)->count());
        $this->commit($this->admin(), $res->json('batch_id'))->assertOk();
        $this->assertSame(2, GradingScale::where('academic_session_id', $s->id)->count());
        $this->assertSame(0, \App\Models\Score::whereHas('registration', fn ($q) => $q->where('academic_session_id', $s->id))->whereNotIn('grade', ['A', 'F'])->whereNull('special_code')->count());

        $again = $this->preview($this->admin(), 'grading', $this->file($headings, [[75, 100, 'A', 5], [0, 74.99, 'F', 0]]), ['session_id' => $s->id]);
        $this->assertSame(['create' => 0, 'update' => 0, 'skip' => 2, 'error' => 0], $again->json('counts'));
        $this->preview($this->officer(), 'grading', $this->file($headings, [[0, 100, 'A', 5]]), ['session_id' => $s->id])->assertForbidden();
        $this->preview($this->unity(), 'grading', $this->file($headings, [[0, 100, 'A', 5]]), ['session_id' => $s->id])->assertForbidden();
    }

    // ---------- Formula injection ----------

    public function test_templates_neutralise_formula_text(): void
    {
        $st = Student::where('school_id', $this->unity()->school_id)->first();
        $st->update(['other_names' => '=HYPERLINK("http://x","y")']);
        $book = $this->template($this->unity(), 'students');
        $found = false;
        foreach ($book->getSheet(0)->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if (str_contains((string) $cell->getValue(), 'HYPERLINK')) {
                    $found = true;
                    $this->assertSame("'=HYPERLINK(\"http://x\",\"y\")", $cell->getValue());
                    $this->assertSame('s', $cell->getDataType());
                }
            }
        }
        $this->assertTrue($found);
        // Uploading the sheet back does not turn the name into a change.
        $res = $this->preview($this->unity(), 'students', $this->fileFromBook($book));
        $this->assertSame(0, $res->json('counts.update'));
    }
}

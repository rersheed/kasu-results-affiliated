<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\CourseRegistration;
use App\Models\Programme;
use App\Models\ResultBatch;
use App\Models\ResultEntryPermission;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\SchoolOfficers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** KASU enables or blocks result entry per school per session. */
class ResultEntryTest extends TestCase
{
    use RefreshDatabase;

    protected array $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
        $this->scope = $this->scope('CCK', 2025, 1, 2); // draft, open for the school
    }

    protected function block(string $code = 'CCK', int $year = 2025, ?string $note = 'Accreditation documents outstanding'): void
    {
        ResultEntryPermission::set(School::where('code', $code)->value('id'), AcademicSession::byYear($year)->id, false, $note, $this->admin());
    }

    protected function regs(?string $code = null)
    {
        return CourseRegistration::with(['student', 'course'])->where('academic_session_id', $this->scope['session_id'])->where('semester', 2)
            ->whereHas('student', fn ($q) => $q->where('school_id', $this->scope['school_id']))
            ->when($code, fn ($q) => $q->whereHas('course', fn ($c) => $c->where('code', $code)))->get();
    }

    protected function officer(): User
    {
        $o = User::where('email', 'officer@crescent.example')->first();
        SchoolOfficers::syncCourses($o, $this->scope['session_id'], [Programme::where('code', 'DPE')->value('id') => ['EDU 112']], null);

        return $o->fresh();
    }

    protected function semesterFile(): string
    {
        $res = $this->actingAs($this->crescent())->get(route('scores.template', ['type' => 'semester'] + $this->scope));
        $res->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        file_put_contents($tmp, $res->streamedContent());
        $book = IOFactory::load($tmp);
        $sheet = $book->getActiveSheet();
        for ($row = 5; $sheet->getCell('A'.$row)->getValue(); $row++) {
            foreach (['C', 'D'] as $col) {
                $sheet->setCellValue($col.$row, 20);
            }
        }
        (new Xlsx($book))->save($tmp);

        return $tmp;
    }

    public function test_blocked_school_cannot_save_upload_double_enter_or_submit_scores(): void
    {
        $this->block();
        $message = 'Result entry for 2025/2026 is not yet enabled by KASU. Contact the Institute of Education. Reason: Accreditation documents outstanding';
        $reg = $this->regs('EDU 112')->first();

        foreach ([$this->crescent(), $this->officer()] as $u) {
            $res = $this->actingAs($u)->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 20, 'exam' => 30]]]);
            $res->assertOk()->assertJson(['saved' => 0]);
            $this->assertSame($message, $res->json('errors.'.$reg->id));

            $up = $this->actingAs($u)->post(route('scores.upload.preview', 'semester'), $this->scope + ['file' => new UploadedFile($this->semesterFile(), 's.xlsx', null, null, true)], ['Accept' => 'application/json']);
            $up->assertStatus(422)->assertJson(['message' => $message]);

            $this->actingAs($u)->postJson(route('scores.double.save'), ['round' => 1, 'entries' => [['registration_id' => $reg->id, 'total' => 50]]])->assertForbidden();
        }
        $this->assertNull($reg->fresh()->score);

        // Submit: the admin gets the message, the officer cannot submit at all.
        $this->actingAs($this->crescent())->post(route('approvals.submit'), $this->scope)->assertSessionHas('error', $message);
        $this->actingAs($this->officer())->post(route('approvals.submit'), $this->scope)->assertForbidden();
        $this->assertNotSame('submitted', ResultBatch::where(['school_id' => $this->scope['school_id'], 'academic_session_id' => $this->scope['session_id'], 'level' => 1, 'semester' => 2])->value('status'));
    }

    public function test_upload_saved_before_the_block_is_refused_at_commit(): void
    {
        $res = $this->actingAs($this->crescent())->post(route('scores.upload.preview', 'semester'), $this->scope + ['file' => new UploadedFile($this->semesterFile(), 's.xlsx', null, null, true)], ['Accept' => 'application/json']);
        $res->assertOk();
        $this->block();
        $done = $this->actingAs($this->crescent())->postJson(route('scores.upload.commit', $res->json('batch_id')));
        $done->assertOk()->assertJson(['saved' => 0]);
        $this->assertStringContainsString('not yet enabled by KASU', $done->json('errors.0'));
    }

    public function test_blocked_school_can_still_view_and_register_students(): void
    {
        $this->block();
        $admin = $this->crescent();
        $this->actingAs($admin)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('auth.entry_block', fn ($m) => str_contains($m, 'Result entry for 2025/2026 is not yet enabled by KASU') && str_contains($m, 'Accreditation documents outstanding')));
        $this->actingAs($admin)->get(route('scores.broadsheet', $this->scope))->assertOk()
            ->assertInertia(fn ($p) => $p->where('blockReason', fn ($m) => str_contains($m, 'not yet enabled by KASU')));
        $this->actingAs($admin)->get(route('results.index', ['view' => 'broadsheet'] + $this->scope('CCK', 2025, 1, 1)))->assertOk();
        $this->actingAs($admin)->get(route('students.index'))->assertOk();
        $this->actingAs($this->officer())->get(route('dashboard'))->assertOk()->assertInertia(fn ($p) => $p->where('auth.entry_block', fn ($m) => $m !== null));

        $this->actingAs($admin)->post(route('students.store'), [
            'surname' => 'Okafor', 'other_names' => 'Chidi Paul', 'sex' => 'M', 'dob' => '2005-03-04',
            'programme_id' => Programme::where('code', 'DPE')->value('id'), 'entry_session_id' => $this->scope['session_id'],
        ])->assertSessionHas('success');
        $this->assertTrue(Student::where('surname', 'Okafor')->exists());

        // Course registration still works.
        $this->actingAs($admin)->post(route('students.electives.save'), $this->scope + ['selections' => []])->assertSessionHasNoErrors();

        // Another school is not affected.
        $this->actingAs($this->unity())->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('auth.entry_block', null));
    }

    public function test_enabling_again_lets_entry_continue_and_keeps_scores(): void
    {
        $reg = $this->regs('EDU 112');
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg[0]->id, 'ca' => 20, 'exam' => 30]]])->assertJson(['saved' => 1]);
        $this->block();
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg[1]->id, 'ca' => 20, 'exam' => 30]]])->assertJson(['saved' => 0]);
        $this->assertEquals(50, $reg[0]->fresh()->score->total);

        $this->actingAs($this->admin())->post(route('admin.result-entry.update'), ['school_ids' => [$this->scope['school_id']], 'session_id' => $this->scope['session_id'], 'enabled' => true, 'note' => 'Fees paid, documents complete'])->assertSessionHas('success');
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg[1]->id, 'ca' => 20, 'exam' => 30]]])->assertJson(['saved' => 1]);
        $this->assertEquals(50, $reg[0]->fresh()->score->total);
    }

    public function test_kasu_diploma_two_second_semester_entry_is_not_affected(): void
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        // Reopen the demo's approved D2 S2 batch so it can be entered.
        ResultBatch::where(['school_id' => $scope['school_id'], 'academic_session_id' => $scope['session_id'], 'level' => 2, 'semester' => 2])->update(['status' => 'draft']);
        $this->block('UCZ', 2025);
        $reg = CourseRegistration::where('academic_session_id', $scope['session_id'])->where('semester', 2)
            ->whereHas('student', fn ($q) => $q->where('school_id', $scope['school_id']))->firstOrFail();
        $this->actingAs($this->admin())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 33, 'exam' => 44]]])
            ->assertOk()->assertJson(['saved' => 1, 'errors' => []]);
        $this->assertEquals(77, $reg->fresh()->score->total);
    }

    public function test_only_kasu_admins_enable_or_block_with_password_and_audit_log(): void
    {
        $payload = ['school_ids' => [$this->scope['school_id']], 'session_id' => $this->scope['session_id'], 'enabled' => false, 'note' => 'Fees outstanding'];
        foreach ([$this->crescent(), $this->user('officer@kasu.edu.ng'), User::where('email', 'officer@crescent.example')->first()] as $u) {
            $this->actingAs($u)->post(route('admin.result-entry.update'), $payload)->assertForbidden();
        }
        $this->assertTrue(ResultEntryPermission::isEnabled($this->scope['school_id'], $this->scope['session_id']));

        // Asks for the password again.
        $this->actingAs($this->admin())->withSession(['auth.password_confirmed_at' => time() - 3600])->post(route('admin.result-entry.update'), $payload)->assertSessionHasErrors('confirm_password');
        ResultEntryPermission::flush();
        $this->assertTrue(ResultEntryPermission::isEnabled($this->scope['school_id'], $this->scope['session_id']));

        $this->actingAs($this->admin())->post(route('admin.result-entry.update'), $payload)->assertSessionHas('success');
        ResultEntryPermission::flush();
        $row = ResultEntryPermission::for($this->scope['school_id'], $this->scope['session_id']);
        $this->assertFalse($row->enabled);
        $this->assertSame('Fees outstanding', $row->note);
        $this->assertSame($this->admin()->id, $row->enabled_by);
        $log = AuditLog::where('action', 'result_entry.blocked')->where('entity_id', $this->scope['school_id'])->latest('id')->first();
        $this->assertSame($this->admin()->id, $log->user_id);
        $this->assertSame('Fees outstanding', $log->after['note']);

        // Bulk: the super admin enables both schools at once.
        $both = School::pluck('id')->all();
        $this->actingAs($this->super())->post(route('admin.result-entry.update'), ['school_ids' => $both, 'session_id' => $this->scope['session_id'], 'enabled' => true])->assertSessionHas('success');
        ResultEntryPermission::flush();
        foreach ($both as $id) {
            $this->assertTrue(ResultEntryPermission::for($id, $this->scope['session_id'])->enabled);
        }
        $this->assertSame(2, AuditLog::where('action', 'result_entry.enabled')->count());
    }

    public function test_schools_page_approvals_and_dashboard_show_the_status(): void
    {
        $this->block();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.schools.index'))->assertOk()->assertInertia(fn ($p) => $p
            ->where('entrySession.name', '2025/2026')
            ->where('schools', fn ($list) => collect($list)->firstWhere('code', 'CCK')['result_entry']['enabled'] === false
                && collect($list)->firstWhere('code', 'CCK')['result_entry']['note'] === 'Accreditation documents outstanding'
                && collect($list)->firstWhere('code', 'UCZ')['result_entry']['enabled'] === true));
        $this->actingAs($admin)->get(route('admin.schools.index', ['entry' => 'blocked']))->assertInertia(fn ($p) => $p->has('schools', 1)->where('schools.0.code', 'CCK'));
        $this->actingAs($admin)->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('stats.entry_blocked', 1));
        $this->actingAs($admin)->get(route('approvals.index', ['session_id' => $this->scope['session_id'], 'semester' => 2]))->assertInertia(fn ($p) => $p
            ->where('rows', fn ($rows) => collect($rows)->firstWhere('school.code', 'CCK')['result_entry']['enabled'] === false));
        // Schools do not get the KASU count.
        $this->actingAs($this->crescent())->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('stats.entry_blocked', null));
    }

    public function test_a_new_session_starts_with_every_school_blocked(): void
    {
        $this->actingAs($this->admin())->post(route('admin.sessions.store'), ['start_year' => 2026, 'copy_setup' => true])->assertSessionHas('success');
        $s = AcademicSession::byYear(2026);
        $rows = ResultEntryPermission::where('academic_session_id', $s->id)->get();
        $this->assertSame(School::count(), $rows->count());
        $this->assertTrue($rows->every(fn ($r) => $r->enabled === false));
        // Existing sessions are untouched.
        $this->assertTrue(ResultEntryPermission::isEnabled($this->scope['school_id'], $this->scope['session_id']));
    }

    public function test_a_new_school_starts_blocked_for_the_current_session(): void
    {
        $this->actingAs($this->admin())->post(route('admin.schools.store'), [
            'name' => 'New College', 'code' => 'NCX', 'email' => 'info@ncx.example', 'programme_ids' => [Programme::where('code', 'DPE')->value('id')],
            'admin_name' => 'NCX Admin', 'admin_email' => 'admin@ncx.example',
        ])->assertSessionHas('success');
        $id = School::where('code', 'NCX')->value('id');
        $this->assertFalse(ResultEntryPermission::isEnabled($id, AcademicSession::current()->id));
    }

    public function test_the_migration_enabled_every_school_for_existing_sessions(): void
    {
        // Run the migration again on the demo data, as it ran on the live database.
        Schema::drop('result_entry_permissions');
        Schema::drop('school_officer_courses');
        $migration = require database_path('migrations/2026_12_26_000100_school_officers_and_result_entry.php');
        $migration->up();
        ResultEntryPermission::flush();
        $this->assertSame(School::count() * AcademicSession::count(), DB::table('result_entry_permissions')->count());
        $this->assertSame(0, DB::table('result_entry_permissions')->where('enabled', false)->count());
        foreach (School::pluck('id') as $school) {
            foreach (AcademicSession::pluck('id') as $session) {
                $this->assertTrue(ResultEntryPermission::isEnabled($school, $session));
            }
        }
        // Existing entry keeps working.
        $reg = $this->regs('EDU 112')->first();
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $reg->id, 'ca' => 20, 'exam' => 30]]])->assertJson(['saved' => 1]);
    }
}

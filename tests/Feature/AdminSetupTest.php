<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Programme;
use App\Models\School;
use App\Models\Setting;
use App\Models\Signatory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AdminSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
    }

    public function test_admin_registers_school_with_first_login_that_must_change_password(): void
    {
        $p = Programme::where('code', 'DPE')->first();
        $res = $this->actingAs($this->admin())->post(route('admin.schools.store'), [
            'name' => 'Hope College of Education', 'code' => 'hce', 'email' => 'info@hope.example', 'programme_ids' => [$p->id],
            'admin_name' => 'Hope Desk', 'admin_email' => 'desk@hope.example', 'allow_extra_users' => true,
        ]);
        $res->assertSessionHas('credentials');
        $school = School::where('code', 'HCE')->firstOrFail();
        $this->assertTrue($school->programmes->contains($p));
        $user = User::where('email', 'desk@hope.example')->first();
        $this->assertTrue($user->must_change_password);
        $this->assertSame($school->id, $user->school_id);

        // First login is forced to change the password.
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('password.force'));
        $this->actingAs($user)->put(route('password.force.update'), ['password' => 'newpassword1', 'password_confirmation' => 'newpassword1'])->assertRedirect(route('dashboard'));
        $this->assertFalse($user->fresh()->must_change_password);
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk();
    }

    public function test_school_completes_its_profile_and_adds_a_user(): void
    {
        $this->actingAs($this->crescent())->post(route('school.profile.update'), ['email' => 'new@crescent.example', 'head_name' => 'Head Name', 'address' => '1 New Road'])->assertSessionHas('success');
        $this->assertSame('Head Name', School::where('code', 'CCK')->value('head_name'));
        $this->actingAs($this->crescent())->post(route('school.users.store'), ['name' => 'Results Officer', 'email' => 'ro@crescent.example'])->assertSessionHas('credentials');
        $this->assertSame(School::where('code', 'CCK')->value('id'), User::where('email', 'ro@crescent.example')->value('school_id'));
    }

    public function test_schools_and_officers_cannot_open_setup_pages(): void
    {
        foreach (['admin.schools.index', 'admin.programmes.index', 'admin.sessions.index', 'admin.grading.index', 'admin.signatories.index', 'admin.settings.index', 'admin.audit.index', 'admin.users.index'] as $r) {
            $this->actingAs($this->crescent())->get(route($r))->assertForbidden();
            $this->actingAs($this->user('officer@kasu.edu.ng'))->get(route($r))->assertForbidden();
        }
        $this->actingAs($this->admin())->get(route('admin.users.index'))->assertForbidden();
        $this->actingAs($this->super())->get(route('admin.users.index'))->assertOk();
    }

    public function test_every_admin_page_renders(): void
    {
        $p = Programme::first();
        foreach (['admin.schools.index', 'admin.programmes.index', 'admin.sessions.index', 'admin.grading.index', 'admin.signatories.index', 'admin.settings.index', 'admin.audit.index'] as $r) {
            $this->actingAs($this->admin())->get(route($r))->assertOk();
        }
        $this->actingAs($this->admin())->get(route('admin.curricula.index'))->assertOk();
        $this->actingAs($this->admin())->get(route('admin.intakes.index'))->assertOk();
        $this->actingAs($this->admin())->get(route('curricula.show', \App\Models\Curriculum::first()))->assertOk();
        foreach (['dashboard', 'students.index', 'approvals.index', 'amendments.index', 'results.index', 'profile.edit'] as $r) {
            $this->actingAs($this->admin())->get(route($r))->assertOk();
        }
        foreach (['dashboard', 'students.index', 'approvals.index', 'results.index', 'school.profile', 'students.electives'] as $r) {
            $this->actingAs($this->unity())->get(route($r))->assertOk();
        }
    }

    public function test_programme_crud(): void
    {
        $p = Programme::create(['name' => 'New Prog', 'code' => 'NP']);
        $this->actingAs($this->admin())->put(route('admin.programmes.update', $p), ['name' => 'New Programme', 'code' => 'np'])->assertSessionHas('success');
        $this->assertSame('NP', $p->fresh()->code);
        $this->actingAs($this->admin())->delete(route('admin.programmes.destroy', $p))->assertSessionHas('success');
        // A programme with students cannot be deleted.
        $this->actingAs($this->admin())->delete(route('admin.programmes.destroy', Programme::where('code', 'DPE')->first()))->assertSessionHas('error');
    }
    public function test_new_session_copies_grading_and_signatories(): void
    {
        $this->actingAs($this->admin())->post(route('admin.sessions.store'), ['start_year' => 2026, 'copy_setup' => true])->assertSessionHas('success');
        $s = AcademicSession::byYear(2026);
        $this->assertSame('2026/2027', $s->name);
        $this->assertSame(6, $s->gradingScales()->count());
        $this->assertSame(2, $s->signatories()->count());
        $this->assertSame(2, $s->windows()->count());
        $this->actingAs($this->admin())->put(route('admin.sessions.update', $s), ['status' => 'open', 'is_current' => true, 'windows' => [['semester' => 1, 'opens_on' => '2027-01-04', 'deadline' => '2027-03-31']]])->assertSessionHas('success');
        $this->assertSame($s->id, AcademicSession::current()->id);
        $this->assertSame('2027-03-31', $s->windows()->where('semester', 1)->first()->deadline->toDateString());
    }

    public function test_grading_scale_change_regrades_and_recalculates(): void
    {
        $s = AcademicSession::byYear(2025);
        $bands = [['min' => 75, 'max' => 100, 'grade' => 'A', 'point' => 5], ['min' => 0, 'max' => 74.99, 'grade' => 'F', 'point' => 0]];
        $this->actingAs($this->admin())->put(route('admin.grading.scale', $s), ['bands' => $bands])->assertSessionHas('success');
        $this->assertSame(0, \App\Models\Score::whereHas('registration', fn ($q) => $q->where('academic_session_id', $s->id))->whereNotIn('grade', ['A', 'F'])->whereNull('special_code')->count());
        // Gaps are rejected.
        $this->actingAs($this->admin())->put(route('admin.grading.scale', $s), ['bands' => [['min' => 50, 'max' => 100, 'grade' => 'A', 'point' => 5], ['min' => 0, 'max' => 40, 'grade' => 'F', 'point' => 0]]])->assertSessionHasNoErrors();
        $this->actingAs($this->admin())->put(route('admin.grading.scale', $s), ['bands' => [['min' => 50, 'max' => 100, 'grade' => 'A', 'point' => 5], ['min' => 10, 'max' => 49.99, 'grade' => 'F', 'point' => 0]]])->assertSessionHasErrors('bands');
    }

    public function test_signatory_with_signature_upload(): void
    {
        $s = AcademicSession::byYear(2025);
        $this->actingAs($this->admin())->post(route('admin.signatories.store', $s), ['name' => 'Registrar Name', 'title' => 'Registrar', 'position' => 'center', 'sort' => 3, 'signature' => UploadedFile::fake()->image('sig.png', 200, 60)])->assertSessionHas('success');
        $sig = Signatory::where('name', 'Registrar Name')->first();
        $this->assertNotNull($sig->signature_path);
    }

    public function test_settings_validation_and_logo(): void
    {
        $base = Setting::allValues();
        $this->actingAs($this->admin())->post(route('admin.settings.update'), array_merge($base, ['ca_max' => 50, 'exam_max' => 60, 'double_entry_required' => false, 'school_sees_sem4_before_approval' => false]))->assertSessionHasErrors('ca_max');
        $this->actingAs($this->admin())->post(route('admin.settings.update'), array_merge($base, ['college_name' => 'College of Education Studies', 'double_entry_required' => true, 'school_sees_sem4_before_approval' => false, 'logo' => UploadedFile::fake()->image('logo.png')]))->assertSessionHas('success');
        $this->assertSame('College of Education Studies', Setting::get('college_name'));
        $this->assertNotNull(Setting::get('logo_path'));
        $this->assertSame('1', Setting::get('double_entry_required'));
    }

    public function test_super_admin_creates_officer_with_duties(): void
    {
        $school = School::first();
        $this->actingAs($this->super())->post(route('admin.users.store'), ['name' => 'Officer Two', 'email' => 'o2@kasu.edu.ng', 'role' => 'kasu_officer', 'is_active' => true, 'assignments' => [['school_id' => $school->id, 'course_id' => null]]])->assertSessionHas('credentials');
        $u = User::where('email', 'o2@kasu.edu.ng')->first();
        $this->assertSame(1, $u->assignments()->count());
        $this->assertTrue($u->canAccessSchool($school->id));
        $this->assertFalse($u->canAccessSchool(School::where('id', '!=', $school->id)->value('id')));
    }

    public function test_inactive_users_cannot_log_in(): void
    {
        $u = $this->crescent();
        $u->update(['is_active' => false]);
        $this->post(route('login'), ['email' => $u->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $u->update(['is_active' => true]);
        $this->post(route('login'), ['email' => $u->email, 'password' => 'password'])->assertRedirect(route('dashboard', absolute: false));
    }
}

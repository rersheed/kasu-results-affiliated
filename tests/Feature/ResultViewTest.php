<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\ResultBatch;
use App\Models\ResultPrint;
use App\Models\Setting;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ResultViewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
    }

    protected function views(): array
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        $student = Student::where('status', 'graduated')->first();

        return [
            'broadsheet' => $scope + ['view' => 'broadsheet'],
            'summary' => $scope + ['view' => 'summary'],
            'course' => $scope + ['view' => 'course', 'course_id' => $this->scopeCourse($scope, 'EDU 212')->id],
            'statement' => ['view' => 'statement', 'student_id' => $student->id, 'session_id' => $scope['session_id'], 'semester' => 2],
            'final' => ['view' => 'final', 'school_id' => $scope['school_id'], 'programme_id' => $scope['programme_id'], 'session_id' => $scope['session_id']],
        ];
    }

    public function test_header_follows_the_required_order(): void
    {
        $res = $this->actingAs($this->admin())->get(route('results.index', $this->views()['broadsheet']));
        $res->assertInertia(fn ($p) => $p->component('Results/Index')
            ->where('result.header.university', 'Kaduna State University')
            ->where('result.header.college', 'College of Education')
            ->where('result.header.institute', 'Institute of Education')
            ->where('result.header.school', 'Unity College of Education, Zaria')
            ->where('result.header.programme', 'Diploma in Education (Primary Education Studies) (Diploma 2)')
            ->where('result.header.title', '2025/2026 Session, Second Semester Result')
            ->where('result.isDraft', false)
            ->has('result.signatories', 2)
            ->has('result.data.rows', 14));
    }

    public function test_every_view_renders_on_screen(): void
    {
        foreach ($this->views() as $name => $params) {
            $this->actingAs($this->admin())->get(route('results.index', $params))
                ->assertOk()->assertInertia(fn ($p) => $p->where('result.view', $name)->has('result.data'));
        }
    }

    public function test_every_view_prints_as_pdf_with_qr_reference(): void
    {
        foreach ($this->views() as $name => $params) {
            $res = $this->actingAs($this->admin())->get(route('results.pdf', $params + ['download' => 1]));
            $res->assertOk();
            $this->assertSame('application/pdf', $res->headers->get('content-type'));
            $this->assertStringStartsWith('%PDF', $res->getContent());
            $this->assertStringContainsString('.pdf', $res->headers->get('content-disposition'));
        }
        $this->assertSame(5, ResultPrint::count());
        $this->assertStringStartsWith('KASU/IOE/RES/', ResultPrint::first()->reference_no);
    }

    public function test_pdf_filename_follows_the_spec(): void
    {
        $res = $this->actingAs($this->admin())->get(route('results.pdf', $this->views()['broadsheet'] + ['download' => 1]));
        $this->assertStringContainsString('UCZ_DPE_D2_2025-2026_S2.pdf', $res->headers->get('content-disposition'));
    }

    public function test_every_view_downloads_as_excel(): void
    {
        foreach ($this->views() as $name => $params) {
            $res = $this->actingAs($this->admin())->get(route('results.excel', $params));
            $res->assertOk();
            $tmp = tempnam(sys_get_temp_dir(), 'r').'.xlsx';
            file_put_contents($tmp, $res->streamedContent());
            $sheet = IOFactory::load($tmp)->getActiveSheet();
            $this->assertSame('Kaduna State University', $sheet->getCell('A1')->getValue(), $name);
            $this->assertSame('Unity College of Education, Zaria', $sheet->getCell('A4')->getValue(), $name);
        }
    }

    public function test_unapproved_results_are_marked_draft(): void
    {
        $params = $this->scope('CCK', 2025, 1, 1) + ['view' => 'broadsheet'];
        $this->actingAs($this->admin())->get(route('results.index', $params))->assertInertia(fn ($p) => $p->where('result.isDraft', true));
        $this->actingAs($this->admin())->get(route('results.pdf', $params));
        $this->assertTrue(ResultPrint::latest('id')->first()->is_draft);
    }

    public function test_qr_verification_page(): void
    {
        $this->actingAs($this->admin())->get(route('results.pdf', $this->views()['statement']));
        $print = ResultPrint::latest('id')->first();
        auth()->logout();
        $this->get(route('verify', $print->qr_token))->assertOk()->assertSee($print->reference_no)->assertSee('was issued by the result portal');
        $this->get(route('verify', 'forged-token'))->assertOk()->assertSee('may be forged');
    }

    public function test_signatories_are_those_of_the_results_session(): void
    {
        $s1 = AcademicSession::byYear(2024);
        $s1->signatories()->first()->update(['name' => 'Old Director']);
        $this->actingAs($this->admin())->get(route('results.index', $this->scope('UCZ', 2024, 1, 1) + ['view' => 'broadsheet']))
            ->assertInertia(fn ($p) => $p->where('result.signatories.0.name', 'Old Director'));
        $this->actingAs($this->admin())->get(route('results.index', $this->views()['broadsheet']))
            ->assertInertia(fn ($p) => $p->where('result.signatories.0.name', 'Exams Officer Name'));
    }

    public function test_school_sees_semester_4_only_after_approval(): void
    {
        $params = $this->views()['broadsheet'];
        $this->actingAs($this->unity())->get(route('results.index', $params))->assertOk();
        ResultBatch::where(['academic_session_id' => $params['session_id'], 'level' => 2, 'semester' => 2])->update(['status' => 'draft']);
        $this->actingAs($this->unity())->get(route('results.index', $params))->assertForbidden();
        Setting::put('school_sees_sem4_before_approval', '1');
        $this->actingAs($this->unity())->get(route('results.index', $params))->assertOk();
    }

    public function test_school_cannot_view_another_schools_results(): void
    {
        // A school asking for another school's sheet is given its own school's sheet instead.
        $this->actingAs($this->crescent())->get(route('results.index', $this->scope('UCZ', 2025, 1, 1) + ['view' => 'broadsheet']))->assertOk()
            ->assertInertia(fn ($p) => $p->where('result.header.school', 'Crescent College of Education, Kaduna'));
        $other = Student::where('school_id', $this->scope('UCZ', 2025, 2, 2)['school_id'])->first();
        $this->actingAs($this->crescent())->get(route('results.index', ['view' => 'statement', 'student_id' => $other->id, 'session_id' => AcademicSession::byYear(2025)->id, 'semester' => 1]))->assertForbidden();
    }

    public function test_final_results_list_class_of_diploma(): void
    {
        $this->actingAs($this->admin())->get(route('results.index', $this->views()['final']))
            ->assertInertia(fn ($p) => $p->where('result.data.graduated', 13)->where('result.data.spillover', 1)->has('result.data.by_class'));
    }
}

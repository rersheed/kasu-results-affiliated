<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\DoubleEntry;
use App\Models\OfficerAssignment;
use App\Models\ResultBatch;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ScoreEntryTest extends TestCase
{
    use RefreshDatabase;

    protected array $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->demo();
        // Crescent first semester submitted, so second semester is open for the school.
        $this->scope = $this->scope('CCK', 2025, 1, 2);
    }

    protected function regs(?string $code = null)
    {
        return CourseRegistration::with(['student', 'course'])->where('academic_session_id', $this->scope['session_id'])->where('semester', 2)
            ->whereHas('student', fn ($q) => $q->where('school_id', $this->scope['school_id']))
            ->when($code, fn ($q) => $q->whereHas('course', fn ($c) => $c->where('code', $code)))->get()
            ->sortBy(fn ($r) => [$r->student->surname])->values();
    }

    protected function download(string $url): string
    {
        $res = $this->actingAs($this->crescent())->get($url);
        $res->assertOk();
        $tmp = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        file_put_contents($tmp, $res->streamedContent());

        return $tmp;
    }

    public function test_grid_save_validates_ranges_and_codes(): void
    {
        $r = $this->regs('EDU 112');
        $res = $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [
            ['registration_id' => $r[0]->id, 'ca' => 35, 'exam' => 50],
            ['registration_id' => $r[1]->id, 'ca' => 45, 'exam' => 10],
            ['registration_id' => $r[2]->id, 'code' => 'ABS'],
            ['registration_id' => $r[3]->id, 'code' => 'XYZ'],
        ]]);
        $res->assertOk()->assertJson(['saved' => 2]);
        $this->assertStringContainsString('CA must be a number from 0 to 40', $res->json('errors.'.$r[1]->id));
        $this->assertStringContainsString('Unknown code', $res->json('errors.'.$r[3]->id));
        $this->assertEquals(85, $r[0]->fresh()->score->total);
        $this->assertSame('ABS', $r[2]->fresh()->score->special_code);
        $this->assertTrue(AuditLog::where('action', 'score.created')->where('entity_id', $r[0]->fresh()->score->id)->exists());
    }

    public function test_total_mode_accepts_a_single_score(): void
    {
        Setting::put('score_mode', 'total');
        $r = $this->regs('EDU 112')->first();
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $r->id, 'total' => 64]]])->assertJson(['saved' => 1]);
        $this->assertSame('B', $r->fresh()->score->grade);
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $r->id, 'total' => 101]]])
            ->assertJsonPath('errors.'.$r->id, 'Score must be a number from 0 to 100');
    }

    public function test_updating_a_score_records_old_and_new_values(): void
    {
        $r = $this->regs('EDU 112')->first();
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $r->id, 'ca' => 20, 'exam' => 20]]]);
        $this->actingAs($this->crescent())->postJson(route('scores.save'), ['entries' => [['registration_id' => $r->id, 'ca' => 30, 'exam' => 20]]]);
        $log = AuditLog::where('action', 'score.updated')->latest('id')->first();
        $this->assertEquals(40, $log->before['total']);
        $this->assertEquals(50, $log->after['total']);
    }

    public function test_paste_matches_rows_by_registration_number(): void
    {
        $r = $this->regs('EDU 114');
        $text = "Reg no\tCA\tExam\n{$r[1]->student->reg_no}\t30\t40\n{$r[0]->student->reg_no}\tABS\nKASU/NOPE/0001\t10\t10\n{$r[2]->student->reg_no}\t50\t50";
        $res = $this->actingAs($this->crescent())->postJson(route('scores.paste'), $this->scope + ['course_id' => $r[0]->course_id, 'text' => $text]);
        $res->assertOk();
        $this->assertCount(2, $res->json('entries'));
        $this->assertSame($r[1]->id, $res->json('entries.0.registration_id'));
        $this->assertSame('ABS', $res->json('entries.1.preview.special_code'));
        $msgs = collect($res->json('errors'))->pluck('message')->implode('|');
        $this->assertStringContainsString('not found', $msgs);
        $this->assertStringContainsString('CA must be', $msgs);
    }

    public function test_excel_per_course_round_trip(): void
    {
        $course = $this->scopeCourse($this->scope, 'EDU 112');
        $tmp = $this->download(route('scores.template', ['type' => 'course'] + $this->scope + ['course_id' => $course->id]));
        $book = IOFactory::load($tmp);
        $sheet = $book->getActiveSheet();
        $this->assertSame('Matric no', $sheet->getCell('A5')->getValue());
        $this->assertSame('CA', $sheet->getCell('C5')->getValue());
        $n = 0;
        for ($row = 6; $sheet->getCell('A'.$row)->getValue(); $row++) {
            $sheet->setCellValue('C'.$row, 20 + $n);
            $sheet->setCellValue('D'.$row, 40);
            $n++;
        }
        $sheet->setCellValue('E7', 'INC');
        $sheet->setCellValue('C8', 55); // CA too high -> error
        (new Xlsx($book))->save($tmp);
        $this->assertSame(8, $n);

        $res = $this->actingAs($this->crescent())->post(route('scores.upload.preview', 'course'), $this->scope + ['course_id' => $course->id, 'file' => new UploadedFile($tmp, 'c.xlsx', null, null, true)]);
        $res->assertOk();
        $this->assertSame(7, $res->json('counts.new'));
        $this->assertCount(1, $res->json('errors'));
        $this->assertSame(0, CourseRegistration::where('course_id', $course->id)->whereHas('score')->where('academic_session_id', $this->scope['session_id'])->whereHas('student', fn ($q) => $q->where('school_id', $this->scope['school_id']))->count());

        $this->actingAs($this->crescent())->postJson(route('scores.upload.commit', $res->json('batch_id')))->assertJson(['saved' => 7]);
        $regs = $this->regs('EDU 112');
        $this->assertSame(7, $regs->filter(fn ($r) => $r->fresh()->score)->count());
        $this->assertSame('INC', $regs[1]->fresh()->score->special_code);

        // Uploading the same values again shows them as unchanged.
        $res2 = $this->actingAs($this->crescent())->post(route('scores.upload.preview', 'course'), $this->scope + ['course_id' => $course->id, 'file' => new UploadedFile($tmp, 'c.xlsx', null, null, true)]);
        $this->assertSame(7, $res2->json('counts.same'));
        $this->assertSame(0, $res2->json('counts.new') + $res2->json('counts.changed'));
    }

    public function test_excel_per_semester_round_trip(): void
    {
        $tmp = $this->download(route('scores.template', ['type' => 'semester'] + $this->scope));
        $book = IOFactory::load($tmp);
        $sheet = $book->getActiveSheet();
        $headers = [];
        foreach ($sheet->getRowIterator(4, 4)->current()->getCellIterator() as $c) {
            $headers[] = $c->getValue();
        }
        $this->assertSame(['Matric no', 'Name', 'EDU 112 CA', 'EDU 112 Exam'], array_slice($headers, 0, 4));
        $cols = count(array_filter($headers));
        for ($row = 5; $sheet->getCell('A'.$row)->getValue(); $row++) {
            for ($c = 3; $c <= $cols; $c++) {
                if ($sheet->getCell([$c, $row])->getValue() !== 'N/A') {
                    $sheet->setCellValue([$c, $row], $c % 2 ? 25 : 35);
                }
            }
        }
        (new Xlsx($book))->save($tmp);
        $res = $this->actingAs($this->crescent())->post(route('scores.upload.preview', 'semester'), $this->scope + ['file' => new UploadedFile($tmp, 's.xlsx', null, null, true)]);
        $res->assertOk();
        $total = $this->regs()->count();
        $this->assertSame($total, $res->json('counts.new'));
        $this->assertSame([], $res->json('errors'));
        $this->actingAs($this->crescent())->postJson(route('scores.upload.commit', $res->json('batch_id')))->assertJson(['saved' => $total]);
        $this->assertEquals(60, $this->regs()->first()->fresh()->score->total);
    }

    public function test_upload_is_refused_when_results_are_locked(): void
    {
        $scope = $this->scope('UCZ', 2024, 1, 1); // approved
        $tmp = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        (new Xlsx(new \PhpOffice\PhpSpreadsheet\Spreadsheet))->save($tmp);
        $this->actingAs($this->admin())->post(route('scores.upload.preview', 'semester'), $scope + ['file' => new UploadedFile($tmp, 's.xlsx', null, null, true)])->assertStatus(422);
    }

    public function test_double_entry_compare_and_settle(): void
    {
        $scope = $this->scope('UCZ', 2025, 2, 2);
        ResultBatch::where(['school_id' => $scope['school_id'], 'academic_session_id' => $scope['session_id'], 'level' => 2, 'semester' => 2])->update(['status' => 'draft']);
        $officer = $this->user('officer@kasu.edu.ng');
        $a1 = $this->admin();
        $a2 = $this->admin2();
        $regs = CourseRegistration::where('academic_session_id', $scope['session_id'])->where('semester', 2)->whereHas('course', fn ($q) => $q->where('code', 'EDU 212'))->get();
        [$x, $y] = [$regs[0], $regs[1]];

        $this->actingAs($officer)->postJson(route('scores.double.save'), ['round' => 1, 'entries' => [['registration_id' => $x->id, 'ca' => 30, 'exam' => 40], ['registration_id' => $y->id, 'ca' => 20, 'exam' => 30]]])->assertJson(['saved' => 2]);
        // Same person cannot do round 2.
        $res = $this->actingAs($officer)->postJson(route('scores.double.save'), ['round' => 2, 'entries' => [['registration_id' => $x->id, 'ca' => 30, 'exam' => 40]]]);
        $this->assertStringContainsString('different officer', $res->json('errors.'.$x->id));
        $this->actingAs($a1)->postJson(route('scores.double.save'), ['round' => 2, 'entries' => [['registration_id' => $x->id, 'ca' => 30, 'exam' => 40], ['registration_id' => $y->id, 'ca' => 20, 'exam' => 35]]])->assertJson(['saved' => 2]);

        $page = $this->actingAs($a2)->get(route('scores.double', $scope + ['course_id' => $x->course_id]));
        $page->assertInertia(fn ($p) => $p->component('Scores/DoubleEntry')->where('rows', fn ($rows) => collect($rows)->where('registration_id', $x->id)->first()['match'] === true && collect($rows)->where('registration_id', $y->id)->first()['match'] === false));

        $this->actingAs($a2)->post(route('scores.double.accept'), $scope + ['course_id' => $x->course_id])->assertSessionHas('success');
        $this->assertEquals(70, $x->fresh()->score->total);
        $this->assertNotEquals(55, $y->fresh()->score?->total);

        // An entrant cannot settle the difference; a third person can.
        $this->actingAs($a1)->post(route('scores.double.resolve'), ['registration_id' => $y->id, 'choice' => '2'])->assertSessionHasErrors('choice');
        $this->actingAs($a2)->post(route('scores.double.resolve'), ['registration_id' => $y->id, 'choice' => '2'])->assertSessionHas('success');
        $this->assertEquals(55, $y->fresh()->score->total);
        $this->assertTrue(AuditLog::where('action', 'double_entry.resolved')->where('entity_id', $y->id)->exists());
    }

    public function test_schools_cannot_use_double_entry(): void
    {
        $this->actingAs($this->crescent())->get(route('scores.double'))->assertForbidden();
    }

    public function test_officer_limited_to_assigned_course(): void
    {
        $officer = $this->user('officer@kasu.edu.ng');
        $r = $this->regs('EDU 112')->first();
        $other = $this->scopeCourse($this->scope, 'EDU 114');
        OfficerAssignment::create(['user_id' => $officer->id, 'school_id' => $this->scope['school_id'], 'course_id' => $other->id]);
        $res = $this->actingAs($officer->fresh())->postJson(route('scores.save'), ['entries' => [['registration_id' => $r->id, 'ca' => 20, 'exam' => 30]]]);
        $this->assertStringContainsString('not assigned', $res->json('errors.'.$r->id));
    }

    public function test_every_entry_screen_renders(): void
    {
        $course = $this->regs('EDU 112')->first();
        foreach (['scores.course' => ['course_id' => $course->course_id], 'scores.student' => ['student_id' => $course->student_id], 'scores.broadsheet' => [], 'scores.upload' => ['type' => 'semester']] as $route => $extra) {
            $this->actingAs($this->crescent())->get(route($route, $this->scope + $extra))->assertOk();
        }
        $this->actingAs($this->crescent())->get(route('scores.course', $this->scope + ['course_id' => $course->course_id]))
            ->assertInertia(fn ($p) => $p->has('rows', 8)->where('blockReason', null)->has('scale', 6));
    }
}

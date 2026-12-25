<?php

namespace Tests\Feature;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Letter;
use App\Models\MatricSequence;
use App\Models\Programme;
use App\Models\School;
use App\Models\Score;
use App\Models\ScoreAmendment;
use App\Models\Student;
use App\Models\User;
use App\Services\ExcelService;
use App\Services\Imports\SchoolImport;
use App\Services\LetterService;
use App\Services\MatricNumbers;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Automatic matric numbers, admission and To Whom It May Concern letters, and the "college" wording. */
class MatricLettersTest extends TestCase
{
    use RefreshDatabase;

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
    }

    protected function dpe(): Programme
    {
        return Programme::where('name', 'Diploma in Education (Primary Education Studies)')->first();
    }

    protected function cck(): School
    {
        return School::where('email', 'info@crescent.example')->first();
    }

    protected function addCrescentStudent(string $surname = 'Newcomer', string $dob = '2006-02-03')
    {
        return $this->actingAs($this->crescent())->post(route('students.store'), [
            'surname' => $surname, 'other_names' => 'Test Person', 'sex' => 'F', 'dob' => $dob,
            'programme_id' => $this->dpe()->id, 'entry_session_id' => AcademicSession::byYear(2025)->id,
        ]);
    }

    /** Fill the student template with rows and upload it as Crescent (preview only). */
    protected function uploadStudents(array $rows)
    {
        $res = $this->actingAs($this->crescent())->get(route('students.template', ['programme_id' => $this->dpe()->id]));
        $path = tempnam(sys_get_temp_dir(), 'stu').'.xlsx';
        $this->tmp[] = $path;
        file_put_contents($path, $res->streamedContent());
        $book = IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        $this->assertSame('Matric number (leave blank)', $sheet->getCell('J5')->getValue());
        foreach ($rows as $i => $r) {
            foreach ($r as $j => $v) {
                $sheet->setCellValue([$j + 1, 6 + $i], $v);
            }
        }
        (new Xlsx($book))->save($path);

        return $this->actingAs($this->crescent())->post(route('students.upload'), ['programme_id' => $this->dpe()->id, 'file' => new UploadedFile($path, 'students.xlsx', null, null, true)]);
    }

    protected function graduate(): Student
    {
        return Student::where('school_id', $this->unity()->school_id)->where('status', 'graduated')->orderBy('id')->firstOrFail();
    }

    protected function enableLetters(string $code): void
    {
        LetterService::setEnabled(School::where('code', $code)->first(), true);
    }

    // ---------------------------------------------------------------- matric numbers

    public function test_demo_students_get_matric_numbers_per_programme_college_and_entry_session(): void
    {
        $unity = Student::where('school_id', $this->unity()->school_id)->orderBy('id')->get();
        $this->assertSame('KASU/DE/DPE/UCZ/24/1001', $unity[0]->matric_no);
        $this->assertSame('KASU/DE/DPE/UCZ/24/1002', $unity[1]->matric_no);
        $crescent = Student::where('school_id', $this->cck()->id)->orderBy('id')->get();
        $this->assertSame('KASU/DE/DPE/CCK/25/1001', $crescent[0]->matric_no, 'another college and session starts again at 1001');
        $this->assertSame($crescent[0]->matric_no, $crescent[0]->reg_no);
        $this->assertSame($crescent[0]->matric_no, $crescent[0]->number);
        $this->assertMatchesRegularExpression(MatricNumbers::PATTERN, $crescent->last()->matric_no);
    }

    public function test_a_new_student_gets_the_next_number_and_it_shows_in_the_message(): void
    {
        $res = $this->addCrescentStudent();
        $res->assertSessionHasNoErrors();
        $st = Student::where('surname', 'Newcomer')->first();
        $this->assertSame('KASU/DE/DPE/CCK/25/1009', $st->matric_no); // 8 Crescent students already
        $this->assertStringContainsString('KASU/DE/DPE/CCK/25/1009', session('success'));
        $this->assertSame(1009, MatricSequence::where(['programme_id' => $this->dpe()->id, 'school_id' => $this->cck()->id])->value('last_serial'));
    }

    public function test_separate_counters_and_no_wrap_after_9999(): void
    {
        $dis = Programme::where('code', 'DIS')->first();
        $s24 = AcademicSession::byYear(2024);
        $s25 = AcademicSession::byYear(2025);
        $this->assertSame('KASU/DE/DIS/CCK/25/1001', MatricNumbers::next($dis, $this->cck(), $s25));
        $this->assertSame('KASU/DE/DIS/CCK/25/1002', MatricNumbers::next($dis, $this->cck(), $s25));
        $this->assertSame('KASU/DE/DPE/CCK/24/1001', MatricNumbers::next($this->dpe(), $this->cck(), $s24));
        $this->assertSame('KASU/DE/DIS/UCZ/25/1001', MatricNumbers::next($dis, School::where('code', 'UCZ')->first(), $s25));
        MatricSequence::where(['programme_id' => $dis->id, 'school_id' => $this->cck()->id, 'academic_session_id' => $s25->id])->update(['last_serial' => 9999]);
        $this->assertSame('KASU/DE/DIS/CCK/25/10000', MatricNumbers::next($dis, $this->cck(), $s25));
    }

    public function test_two_imports_at_once_never_get_the_same_number(): void
    {
        $s25 = AcademicSession::byYear(2025);
        // Two uploads interleaving: each takes numbers from the same locked counter.
        $a = $b = [];
        for ($i = 0; $i < 20; $i++) {
            $a[] = MatricNumbers::next($this->dpe(), $this->cck(), $s25);
            $b[] = MatricNumbers::next($this->dpe(), $this->cck(), $s25);
        }
        $all = array_merge($a, $b);
        $this->assertCount(40, array_unique($all));
        // An upload that read a stale counter still skips a number another upload saved meanwhile.
        $seq = MatricSequence::where(['programme_id' => $this->dpe()->id, 'school_id' => $this->cck()->id, 'academic_session_id' => $s25->id])->first();
        $nextFree = 'KASU/DE/DPE/CCK/25/'.($seq->last_serial + 1);
        Student::where('school_id', $this->cck()->id)->first()->update(['matric_no' => $nextFree]);
        $this->assertNotSame($nextFree, MatricNumbers::next($this->dpe(), $this->cck(), $s25));
        // And the database refuses a duplicate outright.
        $this->expectException(QueryException::class);
        Student::where('school_id', $this->cck()->id)->orderByDesc('id')->first()->update(['matric_no' => $nextFree]);
    }

    public function test_numbers_of_deleted_students_are_not_reused(): void
    {
        $this->addCrescentStudent('First', '2006-01-01');
        $first = Student::where('surname', 'First')->first();
        $this->assertSame('KASU/DE/DPE/CCK/25/1009', $first->matric_no);
        $first->delete();
        $this->addCrescentStudent('Second', '2006-01-02');
        $this->assertSame('KASU/DE/DPE/CCK/25/1010', Student::where('surname', 'Second')->value('matric_no'));
    }

    public function test_excel_upload_numbers_rows_in_order_and_keeps_a_valid_existing_number(): void
    {
        $taken = Student::where('school_id', $this->cck()->id)->value('matric_no');
        $up = $this->uploadStudents([
            ['Alpha', 'One', 'M', '2005-01-02', '', '', 'Kaduna', 'Igabi', '2025/2026', ''],
            ['Bravo', 'Two', 'F', '2005-01-03', '', '', 'Kaduna', 'Igabi', '2025/2026', 'KASU/DE/DPE/CCK/25/1050'],
            ['Charlie', 'Three', 'M', '2005-01-04', '', '', 'Kaduna', 'Igabi', '2025/2026', ''],
            ['Delta', 'Four', 'F', '2005-01-05', '', '', 'Kaduna', 'Igabi', '2025/2026', 'ABC/123'],
            ['Echo', 'Five', 'M', '2005-01-06', '', '', 'Kaduna', 'Igabi', '2025/2026', $taken],
            ['Foxtrot', 'Six', 'M', '2005-01-07', '', '', 'Kaduna', 'Igabi', '2025/2026', 'KASU/DE/DPE/UCZ/25/1001'],
            ['Golf', 'Seven', 'M', '2005-01-08', '', '', 'Kaduna', 'Igabi', '2025/2026', 'KASU/DE/DPE/CCK/25/1050'],
        ]);
        $up->assertOk();
        $errors = collect($up->json('errors'))->pluck('message')->implode(' | ');
        $this->assertStringContainsString('does not match the format', $errors);
        $this->assertStringContainsString('already used by another student', $errors);
        $this->assertStringContainsString('must start with KASU/DE/DPE/CCK/25/', $errors);
        $this->assertStringContainsString('KASU/DE/DPE/CCK/25/1050 is also on row 7', $errors, 'the same number twice in one file');
        $this->assertCount(3, $up->json('rows'));
        $this->assertSame(0, Student::where('surname', 'Alpha')->count(), 'nothing saved before confirming');

        $commit = $this->actingAs($this->crescent())->postJson(route('students.upload.commit', $up->json('batch_id')));
        $commit->assertOk()->assertJsonCount(3, 'created');
        $this->assertSame('KASU/DE/DPE/CCK/25/1009', Student::where('surname', 'Alpha')->value('matric_no'), 'rows are numbered in file order');
        $this->assertSame('KASU/DE/DPE/CCK/25/1050', Student::where('surname', 'Bravo')->value('matric_no'), 'a valid number is kept');
        $this->assertSame('KASU/DE/DPE/CCK/25/1051', Student::where('surname', 'Charlie')->value('matric_no'), 'the counter moved past the kept number');
        $this->assertContains('KASU/DE/DPE/CCK/25/1050', collect($commit->json('created'))->pluck('reg_no')->all());
    }

    public function test_colleges_cannot_edit_a_matric_number_but_kasu_can_with_a_reason(): void
    {
        $st = Student::where('school_id', $this->cck()->id)->orderBy('id')->first();
        $old = $st->matric_no;
        $this->actingAs($this->crescent())->put(route('admin.students.matric', $st), ['matric_no' => 'KASU/DE/DPE/CCK/25/1200', 'reason' => 'Typo at upload'])->assertForbidden();
        // The edit form ignores a matric number sent by the college.
        $this->actingAs($this->crescent())->put(route('students.update', $st), ['surname' => $st->surname, 'other_names' => $st->other_names, 'sex' => $st->sex, 'dob' => $st->dob->toDateString(), 'matric_no' => 'HACKED']);
        $this->assertSame($old, $st->fresh()->matric_no);

        // KASU: reason required, format checked, then saved and audit logged.
        $this->actingAs($this->admin())->put(route('admin.students.matric', $st), ['matric_no' => 'KASU/DE/DPE/CCK/25/1200'])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin())->put(route('admin.students.matric', $st), ['matric_no' => 'KASU/DE/DPE/UCZ/25/1200', 'reason' => 'Typo at upload'])->assertSessionHasErrors('matric_no');
        $this->actingAs($this->admin())->put(route('admin.students.matric', $st), ['matric_no' => 'KASU/DE/DPE/CCK/25/1200', 'reason' => 'Typo at upload'])->assertSessionHasNoErrors();
        $this->assertSame('KASU/DE/DPE/CCK/25/1200', $st->fresh()->matric_no);
        $log = AuditLog::where('action', 'student.matric_corrected')->latest('id')->first();
        $this->assertSame('Typo at upload', $log->reason);
        $this->assertSame($old, $log->before['matric_no']);
        // The correction is behind the password confirmation.
        $this->actingAs($this->admin())->withSession(['auth.password_confirmed_at' => time() - 3600])
            ->put(route('admin.students.matric', $st), ['matric_no' => 'KASU/DE/DPE/CCK/25/1201', 'reason' => 'Again'])->assertSessionHasErrors('confirm_password');
    }

    public function test_generate_missing_numbers_leaves_existing_numbers_alone(): void
    {
        $unity = Student::where('school_id', $this->unity()->school_id)->orderBy('id')->get();
        $keep = $unity->slice(2)->pluck('matric_no', 'id')->all();
        // Two older students without a matric number (they keep their old registration number).
        Student::whereIn('id', [$unity[0]->id, $unity[1]->id])->update(['matric_no' => null]);

        $this->artisan('students:generate-matric')->expectsOutputToContain('2 matric number(s) generated')->assertSuccessful();
        $max = count($unity) + 1000;
        $this->assertSame('KASU/DE/DPE/UCZ/24/'.($max + 1), $unity[0]->fresh()->matric_no, 'oldest first');
        $this->assertSame('KASU/DE/DPE/UCZ/24/'.($max + 2), $unity[1]->fresh()->matric_no);
        $this->assertSame($keep, Student::whereIn('id', array_keys($keep))->orderBy('id')->pluck('matric_no', 'id')->all());
        $this->artisan('students:generate-matric')->expectsOutputToContain('0 matric number(s) generated');

        // The KASU admin button does the same and says how many.
        Student::where('id', $unity[0]->id)->update(['matric_no' => null]);
        $this->actingAs($this->crescent())->post(route('admin.students.generate-matric'))->assertForbidden();
        $this->actingAs($this->admin())->post(route('admin.students.generate-matric'))->assertSessionHas('success', '1 matric number generated.');
    }

    public function test_adding_students_is_blocked_while_a_code_is_missing(): void
    {
        $this->dpe()->update(['code' => '']);
        $this->addCrescentStudent()->assertSessionHasErrors(['programme_id' => 'Students cannot be added yet: the programme "Diploma in Education (Primary Education Studies)" has no code, which the matric number needs. A KASU admin must set the code first.']);
        $this->assertSame(0, Student::where('surname', 'Newcomer')->count());
        $this->dpe()->update(['code' => 'DPE']);
        $this->cck()->update(['code' => '']);
        $this->addCrescentStudent()->assertSessionHasErrors('programme_id');
        $this->assertSame(0, Student::where('surname', 'Newcomer')->count());
    }

    public function test_matric_number_shows_on_result_sheets_and_score_templates(): void
    {
        $st = Student::where('school_id', $this->unity()->school_id)->orderBy('id')->first();
        $st->update(['reg_no' => 'OLD/REG/0001']);
        $scope = $this->scope('UCZ', 2024, 1, 1);
        $res = $this->actingAs($this->admin())->get(route('results.index', $scope + ['view' => 'broadsheet']))->assertOk();
        $this->assertStringContainsString($st->matric_no, json_encode($res->viewData('page')['props'], JSON_UNESCAPED_SLASHES));
        $html = view('pdf.result', [])->getPath(); // the PDF template labels the column "Matric No."
        $this->assertStringContainsString('Matric No.', file_get_contents($html));
        $this->assertStringNotContainsString('Reg. No.', file_get_contents($html));
        $xlsx = $this->actingAs($this->admin())->get(route('results.excel', $scope + ['view' => 'broadsheet']))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'res').'.xlsx';
        $this->tmp[] = $path;
        file_put_contents($path, $xlsx->streamedContent());
        $text = json_encode(IOFactory::load($path)->getSheet(0)->toArray(), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Matric no', $text);
        $this->assertStringContainsString($st->matric_no, $text);
    }

    public function test_score_paste_accepts_matric_or_old_registration_number(): void
    {
        $scope = $this->scope('CCK', 2025, 1, 2);
        $course = \App\Models\CourseRegistration::with('student', 'course')->where('academic_session_id', $scope['session_id'])->where('semester', 2)
            ->whereHas('student', fn ($q) => $q->where('school_id', $scope['school_id']))->get();
        $a = $course->first();
        $b = $course->where('course_id', $a->course_id)->skip(1)->first();
        $b->student->update(['matric_no' => null]); // an older student still known by the registration number
        $text = "Matric no\tCA\tExam\n{$a->student->matric_no}\t30\t40\n{$b->student->reg_no}\t20\t30";
        $res = $this->actingAs($this->crescent())->postJson(route('scores.paste'), $scope + ['course_id' => $a->course_id, 'text' => $text])->assertOk();
        $this->assertCount(2, $res->json('entries'), json_encode($res->json()));
    }

    // ---------------------------------------------------------------- letters

    public function test_college_cannot_generate_letters_until_kasu_enables_them(): void
    {
        $g = $this->graduate();
        $this->assertFalse((bool) School::where('code', 'UCZ')->value('letters_enabled'), 'letters start off');
        $this->actingAs($this->unity())->get(route('letters.index'))->assertForbidden();
        $this->actingAs($this->unity())->get(route('letters.show', [$g, 'admission']))->assertForbidden();

        // Only KASU admins switch it, behind the password confirm, and it is audit logged.
        $ucz = School::where('code', 'UCZ')->value('id');
        $this->actingAs($this->unity())->post(route('admin.letters.switch'), ['school_ids' => [$ucz], 'enabled' => true])->assertForbidden();
        $this->actingAs($this->admin())->withSession(['auth.password_confirmed_at' => time() - 3600])
            ->post(route('admin.letters.switch'), ['school_ids' => [$ucz], 'enabled' => true])->assertSessionHasErrors('confirm_password');
        $this->actingAs($this->admin())->post(route('admin.letters.switch'), ['school_ids' => [$ucz, $this->cck()->id], 'enabled' => true])->assertSessionHas('success');
        $this->assertTrue((bool) School::find($ucz)->letters_enabled);
        $this->assertSame(2, AuditLog::where('action', 'letters.enabled')->count());

        $this->actingAs($this->unity())->get(route('letters.index'))->assertOk();
        $pdf = $this->actingAs($this->unity())->get(route('letters.show', [$g, 'admission']));
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        // Another college's student: refused.
        $other = Student::where('school_id', $this->cck()->id)->first();
        $this->actingAs($this->unity())->get(route('letters.show', [$other, 'admission']))->assertForbidden();
    }

    public function test_result_officers_never_generate_letters(): void
    {
        $this->enableLetters('CCK');
        $officer = User::where('email', 'officer@crescent.example')->first();
        $st = Student::where('school_id', $this->cck()->id)->first();
        $this->actingAs($officer)->get(route('letters.index'))->assertForbidden();
        $this->actingAs($officer)->get(route('letters.show', [$st, 'admission']))->assertForbidden();
        $this->actingAs($officer)->get(route('letters.bulk', ['type' => 'admission', 'programme_id' => $this->dpe()->id, 'session_id' => AcademicSession::byYear(2025)->id]))->assertForbidden();
        $this->assertSame(0, Letter::count());
    }

    public function test_to_whom_it_may_concern_needs_all_four_semesters_approved(): void
    {
        $this->enableLetters('CCK');
        $this->enableLetters('UCZ');
        $st = Student::where('school_id', $this->cck()->id)->first(); // only Diploma 1 First Semester, submitted
        $this->assertSame('Available when all four semesters are approved.', LetterService::refusal($this->crescent(), $st, 'twc'));
        $this->actingAs($this->crescent())->get(route('letters.show', [$st, 'twc']))->assertForbidden();
        $this->actingAs($this->admin())->get(route('letters.show', [$st, 'twc']))->assertForbidden(); // KASU too: results are not complete
        // A pending amendment holds the letter back as well.
        $g = $this->graduate();
        $score = Score::whereHas('registration', fn ($q) => $q->where('student_id', $g->id))->first();
        $am = ScoreAmendment::create(['score_id' => $score->id, 'old_values' => [], 'new_values' => [], 'reason' => 'Check', 'status' => 'pending', 'requested_by' => $this->admin()->id]);
        $this->assertSame('Available when the pending score amendment is decided.', LetterService::refusal($this->unity(), $g, 'twc'));
        $am->update(['status' => 'rejected']);
        $this->assertNull(LetterService::refusal($this->unity(), $g, 'twc'));

        $pdf = $this->actingAs($this->unity())->get(route('letters.show', [$g, 'twc']))->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $letter = Letter::where('type', 'twc')->first();
        $this->assertSame($g->final_class, $letter->snapshot['class']);
        $this->assertSame(number_format($g->final_cgpa, 2), $letter->snapshot['cgpa']);
        $this->assertSame('2024/2025', $letter->snapshot['entry_session']);
        $this->assertSame('2025/2026', $letter->snapshot['final_session']);
    }

    public function test_certificate_issued_stops_the_college_but_kasu_reissues(): void
    {
        $this->enableLetters('UCZ');
        $g = $this->graduate();
        $this->actingAs($this->unity())->post(route('admin.students.certificate', $g), ['issued' => true])->assertForbidden();
        $this->actingAs($this->admin())->post(route('admin.students.certificate', $g), ['issued' => true])->assertSessionHas('success');
        $this->assertNotNull($g->fresh()->certificate_issued_at);
        $this->assertSame($this->admin()->id, $g->fresh()->certificate_issued_by);
        $this->assertTrue(AuditLog::where('action', 'student.certificate_issued')->exists());

        $this->actingAs($this->unity())->get(route('letters.show', [$g, 'twc']))->assertForbidden();
        $this->actingAs($this->unity())->get(route('letters.show', [$g, 'admission']))->assertOk(); // admission letter is still allowed
        $this->actingAs($this->admin())->get(route('letters.show', [$g, 'twc']))->assertOk();
        $this->assertTrue(Letter::where('type', 'twc')->first()->snapshot['reissued']);
    }

    public function test_kasu_can_always_generate_and_the_reference_is_stable(): void
    {
        $st = Student::where('school_id', $this->cck()->id)->first(); // letters are off for Crescent
        $one = $this->actingAs($this->admin())->get(route('letters.show', [$st, 'admission']))->assertOk();
        $this->actingAs($this->admin())->get(route('letters.show', [$st, 'admission']))->assertOk();
        $this->assertSame(1, Letter::count());
        $letter = Letter::first();
        $this->assertMatchesRegularExpression('#^KASU/IOE/ADM/'.now()->year.'/\d{6}$#', $letter->reference);
        $this->assertSame(2, $letter->downloads);
        $this->assertSame($st->matric_no, $letter->snapshot['matric']);
        $this->assertStringContainsString(str_replace('/', '-', $letter->reference), $one->headers->get('content-disposition'));
        $this->assertTrue(AuditLog::where('action', 'letter.generated')->exists());

        // The twc reference uses its own code.
        $this->actingAs($this->admin())->get(route('letters.show', [$this->graduate(), 'twc']))->assertOk();
        $this->assertMatchesRegularExpression('#^KASU/IOE/TWC/#', Letter::where('type', 'twc')->value('reference'));
    }

    public function test_qr_verification_shows_valid_then_revoked(): void
    {
        $g = $this->graduate();
        $this->actingAs($this->admin())->get(route('letters.show', [$g, 'twc']))->assertOk();
        $letter = Letter::first();
        auth()->logout();
        $this->get(route('verify', $letter->qr_token))->assertOk()
            ->assertSee('Valid')->assertSee('To Whom It May Concern')->assertSee($g->full_name)->assertSee($letter->reference)->assertDontSee('Revoked');

        $this->actingAs($this->unity())->post(route('admin.letters.revoke', $letter), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->admin())->post(route('admin.letters.revoke', $letter), [])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin())->post(route('admin.letters.revoke', $letter), ['reason' => 'Issued in error'])->assertSessionHas('success');
        auth()->logout();
        $this->get(route('verify', $letter->qr_token))->assertOk()->assertSee('Revoked')->assertSee('no longer valid');
        // The next download is a new letter with a new reference.
        $this->actingAs($this->admin())->get(route('letters.show', [$g, 'twc']))->assertOk();
        $this->assertSame(2, Letter::count());
        $this->assertNotSame($letter->reference, Letter::latest('id')->first()->reference);
    }

    public function test_bulk_letters_are_one_pdf_for_the_eligible_students(): void
    {
        $this->enableLetters('UCZ');
        $params = ['type' => 'twc', 'programme_id' => $this->dpe()->id, 'session_id' => AcademicSession::byYear(2024)->id];
        $pdf = $this->actingAs($this->unity())->get(route('letters.bulk', $params));
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $graduated = Student::where('school_id', $this->unity()->school_id)->where('status', 'graduated')->count();
        $this->assertGreaterThan(0, $graduated);
        $this->assertSame($graduated, Letter::where('type', 'twc')->count(), 'students with carry-overs are left out');
        // Again: the same references, no new letters.
        $this->actingAs($this->unity())->get(route('letters.bulk', $params))->assertOk();
        $this->assertSame($graduated, Letter::where('type', 'twc')->count());
        // Nobody eligible: a clear error instead of an empty PDF.
        $this->actingAs($this->unity())->get(route('letters.bulk', ['session_id' => AcademicSession::byYear(2025)->id] + $params))->assertSessionHasErrors('type');
    }

    public function test_letters_page_and_wording_settings(): void
    {
        $this->enableLetters('UCZ');
        $page = $this->actingAs($this->unity())->get(route('letters.index'))->assertOk()->viewData('page');
        $this->assertSame('Letters/Index', $page['component']);
        $row = collect($page['props']['students']['data'])->firstWhere('status', 'graduated');
        $this->assertNull($row['twc_refusal']);
        $this->assertNull($row['admission_refusal']);
        $this->assertTrue($page['props']['auth']['user']['letters_enabled']);

        $this->actingAs($this->unity())->get(route('admin.letters.wording'))->assertForbidden();
        $this->actingAs($this->admin())->get(route('admin.letters.wording'))->assertOk();
        $w = LetterService::wording();
        $w['letter_admission_body'] = 'Dear {name}, welcome to {programme} at {college} ({session}). Matric: {matric}.';
        $this->actingAs($this->admin())->put(route('admin.letters.wording.update'), $w)->assertSessionHas('success');
        $this->assertTrue(AuditLog::where('action', 'letters.wording_updated')->exists());
        $g = $this->graduate();
        $filled = LetterService::fill(LetterService::wording()['letter_admission_body'], LetterService::facts($g));
        $this->assertSame('Dear '.$g->full_name.', welcome to Diploma in Education (Primary Education Studies) (DPE) at Unity College of Education, Zaria (2024/2025). Matric: '.$g->matric_no.'.', $filled);
    }

    // ---------------------------------------------------------------- "affiliated colleges" wording

    public function test_users_read_college_instead_of_school(): void
    {
        $this->assertSame('College admin', User::ROLES['school_admin']);
        $this->assertSame('College result officer', User::ROLES['school_officer']);
        $this->assertSame('College code', (new SchoolImport($this->admin()))->headers()['code']);
        $layout = file_get_contents(resource_path('js/Layouts/AppLayout.jsx'));
        $this->assertStringContainsString("name: 'Affiliated colleges'", $layout);
        $this->assertStringContainsString("label: 'My college'", $layout);
        $this->assertStringNotContainsString("name: 'Schools'", $layout);
        $this->assertStringContainsString('Affiliated colleges<br />result processing', file_get_contents(resource_path('js/Layouts/GuestLayout.jsx')));
        // The letter PDF says "college".
        $g = $this->graduate();
        $this->actingAs($this->admin())->get(route('letters.show', [$g, 'admission']))->assertOk();
        $text = LetterService::fill(LetterService::wording()['letter_admission_body'], Letter::first()->snapshot);
        $this->assertStringContainsString('an affiliated college of the University', $text);
        // Messages say college.
        $this->actingAs($this->admin())->put(route('admin.schools.update', $this->cck()), ['name' => $this->cck()->name, 'code' => 'CCK', 'email' => 'info@crescent.example', 'programme_ids' => [$this->dpe()->id], 'status' => 'active'])
            ->assertSessionHas('success', 'College updated.');
        // Help page wording was reworded too.
        $this->assertSame(0, \App\Models\HelpFaq::where('question', 'like', '%school%')->count());
        $this->assertTrue(\App\Models\HelpFaq::where('question', 'How are matric numbers given?')->exists());
    }

    public function test_excel_upload_with_the_old_school_code_header_still_works(): void
    {
        Mail::fake();
        $old = ['School name', 'Short name', 'School code', 'Address', 'LGA', 'State', 'School email', 'Phone', 'Programme codes (comma-separated)', 'Allow extra users (Yes/No)', 'First admin name', 'First admin email'];
        $book = ExcelService::table($old, [['Old Template College', 'Old', 'OTC', '', 'Zaria', 'Kaduna', 'otc@example.com', '', 'DPE', 'No', 'Old Admin', 'old.admin@otc.example']], 'Sheet', ['Old template']);
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $this->tmp[] = $path;
        (new Xlsx($book))->save($path);
        $res = $this->actingAs($this->admin())->post(route('imports.preview', ['type' => 'schools']), ['file' => new UploadedFile($path, 'old.xlsx', null, null, true)], ['Accept' => 'application/json']);
        $res->assertOk();
        $this->assertSame(['create' => 1, 'update' => 0, 'skip' => 0, 'error' => 0], $res->json('counts'));
        $this->actingAs($this->admin())->postJson(route('imports.commit', $res->json('batch_id')))->assertOk();
        $this->assertSame('Old Template College', School::where('code', 'OTC')->value('name'));
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Programme;
use App\Models\ResultBatch;
use App\Models\ResultPrint;
use App\Models\School;
use App\Models\Setting;
use App\Models\Student;
use App\Services\ExcelService;
use App\Services\ResultSheet;
use App\Services\SemesterPlanner;
use App\Support\Scope;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ResultController extends Controller
{
    public const VIEWS = ['broadsheet' => 'Broadsheet', 'summary' => 'Summary sheet', 'statement' => 'Statement of result', 'final' => 'Final results', 'course' => 'Course result'];

    /** Builds everything a result view needs. Returns null when filters are incomplete. */
    protected function build(Request $request): ?array
    {
        $user = $request->user();
        $view = array_key_exists($request->string('view')->toString(), self::VIEWS) ? $request->string('view')->toString() : 'broadsheet';

        if ($view === 'statement') {
            if (! $request->integer('student_id')) {
                return null;
            }
            $student = Student::with(['school', 'programme'])->findOrFail($request->integer('student_id'));
            abort_unless($user->canAccessSchool($student->school_id), 403);
            $session = AcademicSession::findOrFail($request->integer('session_id'));
            $semester = in_array($request->integer('semester'), [1, 2]) ? $request->integer('semester') : 1;
            $level = Enrollment::where('student_id', $student->id)->where('academic_session_id', $session->id)->value('level') ?? 1;
            $batch = ResultBatch::where(['school_id' => $student->school_id, 'programme_id' => $student->programme_id, 'academic_session_id' => $session->id, 'level' => $level, 'semester' => $semester])->first();
            $this->assertSchoolMayView($user, $level, $semester, $batch);
            $data = ResultSheet::statement($student, $session, $semester);
            $line = $session->name.' Session, '.($semester == 1 ? 'First' : 'Second').' Semester Result';

            return [
                'view' => $view, 'data' => $data, 'session_id' => $session->id,
                'header' => ResultSheet::header($student->school, $student->programme, $line, 'Diploma '.$level),
                'isDraft' => ! $batch || $batch->status !== 'approved',
                'paper' => ['a4', 'portrait'],
                'filename' => strtoupper($student->school->code).'_'.str_replace('/', '-', $student->number).'_'.str_replace('/', '-', $session->name).'_S'.$semester,
                'summary' => 'Statement of result: '.$student->number.', '.$line,
                'params' => ['view' => $view, 'student_id' => $student->id, 'session_id' => $session->id, 'semester' => $semester],
            ];
        }

        if ($view === 'final') {
            $schoolId = $user->isSchool() ? $user->school_id : $request->integer('school_id');
            if (! $schoolId || ! $request->integer('programme_id') || ! $request->integer('session_id')) {
                return null;
            }
            abort_unless($user->canAccessSchool($schoolId), 403);
            $school = School::findOrFail($schoolId);
            $programme = Programme::findOrFail($request->integer('programme_id'));
            $session = AcademicSession::findOrFail($request->integer('session_id'));
            $batch = ResultBatch::where(['school_id' => $school->id, 'programme_id' => $programme->id, 'academic_session_id' => $session->id, 'level' => 2, 'semester' => 2])->first();
            $this->assertSchoolMayView($user, 2, 2, $batch);
            $line = $session->name.' Session, Final Results';

            return [
                'view' => $view, 'data' => ResultSheet::final($school, $programme, $session), 'session_id' => $session->id,
                'header' => ResultSheet::header($school, $programme, $line, 'Diploma 2'),
                'isDraft' => ! $batch || $batch->status !== 'approved',
                'paper' => ['a4', 'landscape'],
                'filename' => strtoupper($school->code).'_'.$programme->code.'_'.str_replace('/', '-', $session->name).'_FINAL',
                'summary' => 'Final results: '.$school->name.', '.$programme->code.', '.$session->name,
                'params' => ['view' => $view, 'school_id' => $school->id, 'programme_id' => $programme->id, 'session_id' => $session->id],
            ];
        }

        $scope = Scope::fromRequest($request, false);
        if (! $scope) {
            return null;
        }
        $batch = ResultBatch::where(['school_id' => $scope->school->id, 'programme_id' => $scope->programme->id, 'academic_session_id' => $scope->session->id, 'level' => $scope->level, 'semester' => $scope->semester])->first();
        $this->assertSchoolMayView($user, $scope->level, $scope->semester, $batch);
        $header = ResultSheet::header($scope->school, $scope->programme, $scope->title(), $scope->levelLabel());
        $base = ['session_id' => $scope->session->id, 'header' => $header, 'isDraft' => ! $batch || $batch->status !== 'approved'];

        if ($view === 'course') {
            if (! $request->integer('course_id')) {
                return null;
            }
            $course = Course::findOrFail($request->integer('course_id'));

            return $base + [
                'view' => $view, 'data' => ResultSheet::course($scope, $course), 'paper' => ['a4', 'portrait'],
                'filename' => $scope->fileStem(str_replace(' ', '', $course->code)),
                'summary' => 'Course result: '.$course->code.', '.$scope->school->name.', '.$scope->title(),
                'params' => $scope->params() + ['view' => $view, 'course_id' => $course->id],
            ];
        }
        if ($view === 'summary') {
            return $base + [
                'view' => $view, 'data' => ResultSheet::summary($scope), 'paper' => ['a4', 'portrait'],
                'filename' => $scope->fileStem('SUMMARY'),
                'summary' => 'Summary sheet: '.$scope->school->name.', '.$scope->programme->code.', '.$scope->levelLabel().', '.$scope->title(),
                'params' => $scope->params() + ['view' => $view],
            ];
        }
        $data = ResultSheet::broadsheet($scope);

        return $base + [
            'view' => 'broadsheet', 'data' => $data, 'paper' => [count($data['courses']) > 6 ? 'a3' : 'a4', 'landscape'],
            'filename' => $scope->fileStem(),
            'summary' => 'Broadsheet: '.$scope->school->name.', '.$scope->programme->code.', '.$scope->levelLabel().', '.$scope->title(),
            'params' => $scope->params() + ['view' => 'broadsheet'],
        ];
    }

    /** Schools see Diploma 2 Second Semester results only after approval, unless KASU allows earlier viewing. */
    protected function assertSchoolMayView($user, int $level, int $semester, ?ResultBatch $batch): void
    {
        if ($user->isSchool() && $level == 2 && $semester == 2 && ! Setting::get('school_sees_sem4_before_approval') && (! $batch || $batch->status !== 'approved')) {
            abort(403, 'Diploma 2, Second Semester results are released to colleges after KASU approves them.');
        }
    }

    public function index(Request $request)
    {
        $built = $this->build($request);
        $user = $request->user();
        $students = [];
        if ($request->string('view')->toString() === 'statement' && ($scope = Scope::fromRequest($request, false))) {
            $students = $scope->studentsQuery()->get()->map(fn ($s) => ['id' => $s->id, 'reg_no' => $s->number, 'full_name' => $s->full_name])->values();
        }
        $courses = [];
        if ($request->string('view')->toString() === 'course' && ($scope = Scope::fromRequest($request, false))) {
            $courses = $scope->courses()->map(fn ($c) => $c->only(['id', 'code', 'title']))->values();
        }
        if ($built) {
            $built['signatories'] = ResultSheet::signatories($built['session_id']);
            unset($built['header']['logo_path'], $built['header']['watermark_path']);
            foreach ($built['signatories'] as &$s) {
                unset($s['signature_path']);
            }
        }

        return Inertia::render('Results/Index', [
            'views' => self::VIEWS,
            'view' => $request->string('view', 'broadsheet')->toString(),
            'filters' => $request->only(['school_id', 'programme_id', 'session_id', 'level', 'semester', 'course_id', 'student_id']),
            'filterOptions' => FilterOptions::for($user),
            'result' => $built,
            'students' => $students,
            'courses' => $courses,
            'footer' => Setting::get('footer_note'),
            'mode' => \App\Services\ScoreService::mode(),
        ]);
    }

    public static function qrDataUri(string $text): string
    {
        $opts = new QROptions(['outputInterface' => QRGdImagePNG::class, 'outputBase64' => true, 'scale' => 4, 'quietzoneSize' => 1]);

        return (new QRCode($opts))->render($text);
    }

    public function pdf(Request $request)
    {
        $built = $this->build($request);
        abort_unless($built, 422, 'Choose all the filters first.');
        $year = now()->year;
        $print = ResultPrint::create([
            'reference_no' => 'KASU/IOE/RES/'.$year.'/'.str_pad((string) (ResultPrint::count() + 1), 6, '0', STR_PAD_LEFT),
            'qr_token' => Str::random(40), 'view' => $built['view'], 'params' => $built['params'],
            'summary' => $built['summary'], 'is_draft' => $built['isDraft'], 'printed_by' => $request->user()->id,
        ]);
        $verifyUrl = route('verify', $print->qr_token);
        $pdf = Pdf::loadView('pdf.result', [
            'r' => $built, 'h' => $built['header'], 'd' => $built['data'],
            'signatories' => ResultSheet::signatories($built['session_id']),
            'qr' => self::qrDataUri($verifyUrl), 'verifyUrl' => $verifyUrl, 'reference' => $print->reference_no,
            'footer' => Setting::get('footer_note'), 'watermark' => Setting::get('watermark_text'),
            'printedAt' => now()->format('d M Y, H:i'), 'mode' => \App\Services\ScoreService::mode(),
        ])->setPaper($built['paper'][0], $built['paper'][1])->setOption(['isRemoteEnabled' => false, 'dpi' => 96, 'defaultFont' => 'DejaVu Sans']);
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $w = $canvas->get_width();
        $h = $canvas->get_height();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans');
        $ref = $print->reference_no;
        // The watermark leaves the drawing opacity low, so reset it before writing page numbers.
        $canvas->page_script(function ($pageNumber, $pageCount, $canvas) use ($font, $w, $h, $ref) {
            $canvas->set_opacity(1);
            $canvas->text($w - 110, $h - 20, "Page $pageNumber of $pageCount", $font, 7, [0.25, 0.25, 0.25]);
            $canvas->text(24, $h - 20, $ref, $font, 7, [0.25, 0.25, 0.25]);
        });
        AuditLog::record('result.printed', 'result_print', $print->id, null, $built['params']);
        $name = $built['filename'].'.pdf';

        return $request->boolean('download') ? $pdf->download($name) : $pdf->stream($name);
    }

    public function excel(Request $request)
    {
        $built = $this->build($request);
        abort_unless($built, 422, 'Choose all the filters first.');
        $h = $built['header'];
        $intro = array_filter([$h['university'], $h['college'], $h['institute'], $h['school'], $h['programme'], $h['title'], $built['isDraft'] ? 'DRAFT: not yet approved' : null]);
        $d = $built['data'];
        $mode = \App\Services\ScoreService::mode();
        switch ($built['view']) {
            case 'broadsheet':
                $headers = ['S/N', 'Matric no', 'Name'];
                foreach ($d['courses'] as $c) {
                    $headers[] = $c['code'].' ('.$c['credit_units'].')';
                }
                $headers = array_merge($headers, ['TCR', 'TCE', 'TWP', 'GPA', 'CTCR', 'CTCE', 'CTWP', 'CGPA', 'Remark']);
                $rows = [];
                foreach ($d['rows'] as $i => $row) {
                    $line = [$i + 1, $row['student']['reg_no'], $row['student']['name']];
                    foreach ($d['courses'] as $c) {
                        $cell = $row['cells'][$c['id']] ?? null;
                        $line[] = ! $cell ? '' : ($cell['code'] ?: ($cell['total'] === null ? '' : rtrim(rtrim(number_format($cell['total'], 2), '0'), '.').' '.$cell['grade'])).($cell['carry'] ? ' *' : '');
                    }
                    $r = $row['result'] ?? [];
                    $rows[] = array_merge($line, [$r['tcr'] ?? '', $r['tce'] ?? '', $r['twp'] ?? '', $r['gpa'] ?? '', $r['ctcr'] ?? '', $r['ctce'] ?? '', $r['ctwp'] ?? '', $r['cgpa'] ?? '', $r['remark'] ?? '']);
                }
                break;
            case 'summary':
                $headers = ['Course', 'Title', 'Units', 'Registered', 'Scored', 'Passed', 'Pass rate %', 'Grades'];
                $rows = array_map(fn ($c) => [$c['code'], $c['title'], $c['credit_units'], $c['registered'], $c['scored'], $c['passed'], $c['pass_rate'], collect($c['distribution'])->map(fn ($n, $g) => "$g: $n")->implode(', ')], $d['courses']);
                $intro[] = 'Students: '.$d['students'].' | Passed all: '.$d['passed_all'].' | With carry-overs: '.$d['with_carry_overs'].' | Highest GPA: '.$d['highest_gpa'].' | Lowest GPA: '.$d['lowest_gpa'].' | Average GPA: '.$d['average_gpa'];
                break;
            case 'statement':
                $intro[] = $d['student']['reg_no'].' | '.$d['student']['full_name'];
                $headers = ['Course', 'Title', 'Units', 'CA', 'Exam', 'Total', 'Grade', 'Point', 'Weighted'];
                $rows = array_map(fn ($c) => [$c['code'].($c['carry'] ? ' *' : ''), $c['title'], $c['credit_units'], $c['ca'], $c['exam'], $c['total'], $c['code_special'] ?: $c['grade'], $c['grade_point'], $c['weighted']], $d['courses']);
                if ($r = $d['result']) {
                    $rows[] = ['', '', '', '', '', '', '', '', ''];
                    $rows[] = ['TCR '.$r['tcr'], 'TCE '.$r['tce'], 'TWP '.$r['twp'], 'GPA '.$r['gpa'], 'CTCR '.$r['ctcr'], 'CTCE '.$r['ctce'], 'CTWP '.$r['ctwp'], 'CGPA '.$r['cgpa'], $r['remark']];
                }
                break;
            case 'final':
                $headers = ['S/N', 'Matric no', 'Name', 'Total units', 'Units passed', 'Weighted points', 'Final CGPA', 'Class of diploma', 'Status', 'Outstanding'];
                $rows = array_map(fn ($r, $i) => [$i + 1, $r['student']['reg_no'], $r['student']['name'], $r['ctcr'], $r['ctce'], $r['ctwp'], $r['cgpa'], $r['class'], ucfirst($r['status']), implode(', ', $r['outstanding'])], $d['rows'], array_keys($d['rows']));
                break;
            default:
                $intro[] = 'Course: '.$d['course']['code'].' '.$d['course']['title'].' ('.$d['course']['credit_units'].' units)';
                $headers = $mode === 'split' ? ['S/N', 'Matric no', 'Name', 'CA', 'Exam', 'Total', 'Grade'] : ['S/N', 'Matric no', 'Name', 'Total', 'Grade'];
                $rows = array_map(fn ($r, $i) => $mode === 'split' ? [$i + 1, $r['reg_no'], $r['name'].($r['carry'] ? ' *' : ''), $r['ca'], $r['exam'], $r['total'], $r['grade']] : [$i + 1, $r['reg_no'], $r['name'], $r['total'], $r['grade']], $d['rows'], array_keys($d['rows']));
        }
        AuditLog::record('result.downloaded_excel', 'result', null, null, $built['params']);

        return ExcelService::download(ExcelService::table($headers, $rows, self::VIEWS[$built['view']], $intro), $built['filename'].'.xlsx');
    }

    public function verify(string $token)
    {
        $print = ResultPrint::where('qr_token', $token)->first();
        $letter = $print ? null : \App\Models\Letter::with('student.school', 'student.programme')->where('qr_token', $token)->first();

        return view('verify', [
            'print' => $print, 'letter' => $letter,
            'printedBy' => $print?->printed_by ? \App\Models\User::find($print->printed_by)?->name : null,
        ]);
    }
}

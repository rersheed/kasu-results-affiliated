<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Course;
use App\Models\CourseRegistration;
use App\Models\Programme;
use App\Models\School;
use App\Support\Scope;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExcelService
{
    public const STUDENT_COLUMNS = ['Surname', 'Other names', 'Sex (M/F)', 'Date of birth (YYYY-MM-DD)', 'Phone', 'Email', 'State', 'LGA', 'Entry session (e.g. 2025/2026)', 'Matric number (leave blank)'];

    /** The student's number column in score sheets; old files headed "Reg no" are still read. */
    public const NUMBER_HEADINGS = ['Matric no', 'Reg no'];

    public static function download(Spreadsheet $book, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** Characters that make Excel/LibreOffice treat a text cell as a formula (CSV/formula injection). */
    public const FORMULA_START = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * Text that would start a formula gets a leading single quote, so a name such as
     * =HYPERLINK("http://x","y") is shown as text and never runs.
     */
    public static function safeText(string $v): string
    {
        return $v !== '' && in_array($v[0], self::FORMULA_START, true) ? "'".$v : $v;
    }

    /**
     * Write one cell. Every cell the app writes goes through here: numbers stay numbers, all other
     * values are written as strings (never as formulas), with formula-like text neutralised.
     * Numeric strings with a leading zero (phone numbers, reg-number parts) stay text.
     */
    public static function cell(Worksheet $sheet, string $coordinate, $v): void
    {
        if ($v === null || $v === '') {
            return;
        }
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v) && ! preg_match('/^\s|\s$/', $v) && ! (str_starts_with($v, '0') && strlen($v) > 1 && ! str_starts_with($v, '0.')))) {
            $sheet->setCellValueExplicit($coordinate, $v + 0, DataType::TYPE_NUMERIC);

            return;
        }
        $sheet->setCellValueExplicit($coordinate, static::safeText(is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v), DataType::TYPE_STRING);
    }

    /** Write a header row plus data rows, styled, onto a new workbook. */
    public static function table(array $headers, array $rows, string $title = 'Sheet1', array $intro = []): Spreadsheet
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '-', $title), 0, 31));
        $r = 1;
        foreach ($intro as $line) {
            static::cell($sheet, 'A'.$r, $line);
            $sheet->getStyle('A'.$r)->getFont()->setBold(true);
            $r++;
        }
        if ($intro) {
            $r++;
        }
        $headerRow = $r;
        foreach (array_values($headers) as $i => $h) {
            static::cell($sheet, Coordinate::stringFromColumnIndex($i + 1).$r, $h);
        }
        $last = Coordinate::stringFromColumnIndex(max(1, count($headers)));
        $style = $sheet->getStyle("A{$r}:{$last}{$r}");
        $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F5130');
        foreach ($rows as $row) {
            $r++;
            foreach (array_values($row) as $i => $v) {
                static::cell($sheet, Coordinate::stringFromColumnIndex($i + 1).$r, $v);
            }
        }
        foreach (range(1, count($headers)) as $i) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
        $sheet->freezePane('A'.($headerRow + 1));

        return $book;
    }

    /** Read the first sheet into rows of trimmed strings, starting from the header row that contains $marker. */
    public static function read(string $path, string|array $marker): array
    {
        $sheet = IOFactory::load($path)->getActiveSheet();
        $raw = $sheet->toArray(null, true, false, false);
        $start = null;
        $markers = (array) $marker;
        foreach ($raw as $i => $row) {
            if (collect($row)->contains(fn ($c) => is_string($c) && collect($markers)->contains(fn ($m) => strcasecmp(trim($c), $m) === 0))) {
                $start = $i;
                break;
            }
        }
        if ($start === null) {
            return ['headers' => [], 'rows' => []];
        }
        $headers = array_map(fn ($h) => trim((string) $h), $raw[$start]);
        $rows = [];
        foreach (array_slice($raw, $start + 1, null, true) as $i => $row) {
            if (collect($row)->filter(fn ($c) => $c !== null && trim((string) $c) !== '')->isEmpty()) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $j => $h) {
                if ($h === '') {
                    continue;
                }
                $v = $row[$j] ?? null;
                $assoc[$h] = is_string($v) ? trim($v) : $v;
            }
            $rows[] = ['line' => $i + 1, 'data' => $assoc];
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    // ---------- Students ----------

    public static function studentTemplate(Programme $programme, School $school, AcademicSession $session): Spreadsheet
    {
        $example = ['Abdullahi', 'Aisha Musa', 'F', '2004-05-12', '08030000000', 'aisha@example.com', 'Kaduna', 'Zaria', $session->name, ''];

        return static::table(static::STUDENT_COLUMNS, [$example], 'Students', [
            'Student registration template: '.$school->name,
            'Programme: '.$programme->name.' ('.$programme->code.')',
            'Replace the example row. One student per row. Do not change the column headings. Leave "Matric number" blank: a number such as '.MatricNumbers::format($programme, $school, $session, MatricNumbers::FIRST).' is given to each student in the order of the rows. Fill it only for a student who already has a matric number.',
        ]);
    }

    public static function parseStudents(string $path, School $school, Programme $programme): array
    {
        $sheet = static::read($path, 'Surname');
        $ok = []; $errors = []; $seen = []; $seenMatric = [];
        if (! $sheet['headers']) {
            return ['rows' => [], 'errors' => [['line' => 0, 'message' => 'Could not find the "Surname" heading. Use the downloaded template.']]];
        }
        $sessions = AcademicSession::pluck('id', 'name');
        foreach ($sheet['rows'] as $row) {
            $d = $row['data'];
            $line = $row['line'];
            $sn = (string) ($d['Surname'] ?? '');
            $on = (string) ($d['Other names'] ?? '');
            $sex = strtoupper((string) ($d['Sex (M/F)'] ?? ''));
            $dobRaw = $d['Date of birth (YYYY-MM-DD)'] ?? null;
            $sessName = (string) ($d['Entry session (e.g. 2025/2026)'] ?? '');
            $rowErrors = [];
            if ($sn === '' || $on === '') {
                $rowErrors[] = 'Surname and other names are required';
            }
            if ($sex !== '' && ! in_array($sex, ['M', 'F'])) {
                $rowErrors[] = 'Sex must be M or F';
            }
            $dob = null;
            if ($dobRaw !== null && $dobRaw !== '') {
                if (is_numeric($dobRaw)) {
                    $dob = XlDate::excelToDateTimeObject((float) $dobRaw)->format('Y-m-d');
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dobRaw) && strtotime($dobRaw)) {
                    $dob = $dobRaw;
                } elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', (string) $dobRaw, $m)) {
                    $dob = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
                } else {
                    $rowErrors[] = 'Date of birth must look like 2004-05-12';
                }
            } else {
                $rowErrors[] = 'Date of birth is required (used to catch duplicates)';
            }
            if (! isset($sessions[$sessName])) {
                $rowErrors[] = "Entry session \"$sessName\" does not exist";
            } elseif (! \App\Models\Curriculum::forIntake($programme->id, $sessions[$sessName])) {
                $rowErrors[] = \App\Models\Curriculum::noneMessage($programme, AcademicSession::find($sessions[$sessName]));
            }
            $email = (string) ($d['Email'] ?? '');
            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $rowErrors[] = 'Email is not valid';
            }
            // An existing matric number may be typed in; otherwise one is issued when saving.
            $matric = strtoupper(trim((string) ($d['Matric number (leave blank)'] ?? $d['Matric number'] ?? $d['Matric no'] ?? '')));
            if ($matric !== '' && isset($sessions[$sessName])) {
                if ($err = MatricNumbers::check($matric, $programme, $school, AcademicSession::find($sessions[$sessName]))) {
                    $rowErrors[] = $err;
                } elseif (isset($seenMatric[$matric])) {
                    $rowErrors[] = 'Matric number '.$matric.' is also on row '.$seenMatric[$matric];
                }
            }
            $key = mb_strtolower($sn.'|'.$on.'|'.$dob);
            if (! $rowErrors && isset($seen[$key])) {
                $rowErrors[] = 'Duplicate of row '.$seen[$key].' in this file';
            }
            if (! $rowErrors && ($dup = RegistrationService::findDuplicate($sn, $on, $dob))) {
                $rowErrors[] = 'Already registered as '.$dup->number.' at '.$dup->school->name;
            }
            if ($rowErrors) {
                $errors[] = ['line' => $line, 'name' => trim($sn.' '.$on), 'message' => implode('; ', $rowErrors)];

                continue;
            }
            $seen[$key] = $line;
            if ($matric !== '') {
                $seenMatric[$matric] = $line;
            }
            $ok[] = [
                'matric_no' => $matric !== '' ? $matric : null,
                'line' => $line, 'programme_id' => $programme->id, 'entry_session_id' => $sessions[$sessName],
                'surname' => $sn, 'other_names' => $on, 'sex' => $sex ?: null, 'dob' => $dob,
                'phone' => (string) ($d['Phone'] ?? '') ?: null, 'email' => $email ?: null,
                'state' => (string) ($d['State'] ?? '') ?: null, 'lga' => (string) ($d['LGA'] ?? '') ?: null,
                'session' => $sessName,
            ];
        }

        return ['rows' => $ok, 'errors' => $errors];
    }

    // ---------- Scores ----------

    public static function scoreHeaders(string $prefix = ''): array
    {
        return ScoreService::mode() === 'split' ? [$prefix.'CA', $prefix.'Exam'] : [$prefix.'Total'];
    }

    public static function courseTemplate(Scope $scope, Course $course): Spreadsheet
    {
        $regs = $scope->registrationsQuery()->where('course_id', $course->id)->with(['student', 'score'])->get()
            ->sortBy(fn ($r) => [$r->student->surname, $r->student->other_names]);
        $split = ScoreService::mode() === 'split';
        $headers = array_merge(['Matric no', 'Name'], static::scoreHeaders(), ['Code (ABS/INC)']);
        $rows = $regs->map(fn ($r) => array_merge(
            [$r->student->number, $r->student->full_name],
            $split ? [$r->score?->ca, $r->score?->exam] : [$r->score?->total],
            [$r->score?->special_code]
        ))->values()->all();

        return static::table($headers, $rows, $course->code, [
            $scope->school->name.' | '.$scope->programme->code.' | '.$scope->levelLabel().' | '.$scope->title(),
            'Course: '.$course->code.' '.$course->title.' ('.$course->credit_units.' units)',
            $split ? 'Enter CA and Exam; the total is added for you. Use the Code column for absent (ABS) or incomplete (INC).' : 'Enter the total score out of 100. Use the Code column for absent (ABS) or incomplete (INC).',
        ]);
    }

    public static function semesterTemplate(Scope $scope, ?\App\Models\User $user = null): Spreadsheet
    {
        $courses = $scope->courses();
        // A school result officer gets only the columns of the courses assigned to them.
        if ($user?->isSchoolOfficer()) {
            $courses = $courses->filter(fn ($c) => $user->canEnterCourse($scope->school->id, $c->id, $scope->session->id))->values();
        }
        $regs = $scope->registrationsQuery()->with('score')->get()->groupBy('student_id');
        $students = $scope->studentsQuery()->get()->filter(fn ($s) => isset($regs[$s->id]));
        $split = ScoreService::mode() === 'split';
        $headers = ['Matric no', 'Name'];
        foreach ($courses as $c) {
            foreach (static::scoreHeaders($c->code.' ') as $h) {
                $headers[] = $h;
            }
        }
        $rows = [];
        foreach ($students as $st) {
            $mine = $regs[$st->id]->keyBy('course_id');
            $row = [$st->number, $st->full_name];
            foreach ($courses as $c) {
                $r = $mine[$c->id] ?? null;
                $s = $r?->score;
                $val = fn ($v) => $r ? ($s?->special_code ?: $v) : 'N/A';
                if ($split) {
                    $row[] = $val($s?->ca);
                    $row[] = $r ? ($s?->special_code ? '' : $s?->exam) : 'N/A';
                } else {
                    $row[] = $val($s?->total);
                }
            }
            $rows[] = $row;
        }

        return static::table($headers, $rows, 'Semester', [
            $scope->school->name.' | '.$scope->programme->code.' | '.$scope->levelLabel().' | '.$scope->title(),
            'One row per student, one column per course'.($split ? ' (CA and Exam)' : '').'. Type ABS or INC in the '.($split ? 'CA' : 'score').' cell for absent or incomplete. N/A means the student does not take that course.',
        ]);
    }

    /**
     * Compare an uploaded score sheet with what is stored. Returns rows with status new/changed/same and errors.
     * $columns maps course_id => [ca header, exam header] (split) or [total header].
     */
    protected static function compare(Scope $scope, array $sheetRows, array $columns): array
    {
        $regs = $scope->registrationsQuery()->with(['student', 'score', 'course'])->get();
        // A row may give the matric number or the old registration number.
        $byKey = [];
        $known = [];
        foreach ($regs as $r) {
            foreach (\App\Models\Student::numberKeys($r->student) as $k) {
                $byKey[$k.'|'.$r->course_id] = $r;
                $known[$k] = true;
            }
        }
        $split = ScoreService::mode() === 'split';
        $out = []; $errors = []; $counts = ['new' => 0, 'changed' => 0, 'same' => 0];
        foreach ($sheetRows as $row) {
            $reg = strtoupper(trim((string) ($row['data']['Matric no'] ?? $row['data']['Reg no'] ?? '')));
            if ($reg === '') {
                continue;
            }
            if (! isset($known[$reg])) {
                $errors[] = ['line' => $row['line'], 'name' => $reg, 'message' => 'Matric number not found in this college, programme and semester'];

                continue;
            }
            foreach ($columns as $courseId => $cols) {
                $cellA = $row['data'][$cols[0]] ?? null;
                $cellB = isset($cols[1]) ? ($row['data'][$cols[1]] ?? null) : null;
                if (is_string($cellA) && strtoupper($cellA) === 'N/A') {
                    continue;
                }
                $r = $byKey[$reg.'|'.$courseId] ?? null;
                $hasValue = ($cellA !== null && $cellA !== '') || ($cellB !== null && $cellB !== '') || ($cols['code'] ?? null);
                $codeCell = isset($cols['code']) ? ($row['data'][$cols['code']] ?? null) : null;
                if (! $r) {
                    if (($cellA !== null && $cellA !== '') || ($cellB !== null && $cellB !== '')) {
                        $errors[] = ['line' => $row['line'], 'name' => $reg, 'message' => 'Not registered for '.Course::find($courseId)?->code];
                    }

                    continue;
                }
                $input = [];
                if ($codeCell) {
                    $input['code'] = $codeCell;
                } elseif (is_string($cellA) && preg_match('/^[A-Za-z]+$/', $cellA)) {
                    $input['code'] = $cellA;
                } elseif ($split) {
                    $input['ca'] = $cellA;
                    $input['exam'] = $cellB;
                } else {
                    $input['total'] = $cellA;
                }
                [$vals, $err] = ScoreService::normalise($input);
                if ($err) {
                    $errors[] = ['line' => $row['line'], 'name' => $reg.' '.$r->course->code, 'message' => $err];

                    continue;
                }
                $old = $r->score ? $r->score->only(['ca', 'exam', 'total', 'special_code']) : null;
                $isEmpty = $vals['total'] === null && $vals['special_code'] === null;
                if ($isEmpty && ! $old) {
                    continue;
                }
                $status = ! $old ? 'new' : (static::same($old, $vals) ? 'same' : 'changed');
                $counts[$status]++;
                if ($status === 'same') {
                    continue;
                }
                $out[] = [
                    'registration_id' => $r->id, 'reg_no' => $r->student->number, 'name' => $r->student->full_name,
                    'course' => $r->course->code, 'old' => $old, 'new' => $vals, 'status' => $status,
                ];
            }
        }

        return ['rows' => $out, 'errors' => $errors, 'counts' => $counts];
    }

    protected static function same(array $old, array $new): bool
    {
        foreach (['ca', 'exam', 'total'] as $k) {
            if (($old[$k] === null) !== ($new[$k] === null) || ($old[$k] !== null && abs($old[$k] - $new[$k]) > 0.001)) {
                return false;
            }
        }

        return ($old['special_code'] ?? null) === ($new['special_code'] ?? null);
    }

    public static function parseCourseScores(string $path, Scope $scope, Course $course): array
    {
        $sheet = static::read($path, static::NUMBER_HEADINGS);
        if (! $sheet['headers']) {
            return ['rows' => [], 'errors' => [['line' => 0, 'message' => 'Could not find the "Matric no" heading. Use the downloaded template.']], 'counts' => ['new' => 0, 'changed' => 0, 'same' => 0]];
        }
        $cols = array_merge(static::scoreHeaders(), ['code' => 'Code (ABS/INC)']);

        return static::compare($scope, $sheet['rows'], [$course->id => $cols]);
    }

    public static function parseSemesterScores(string $path, Scope $scope, ?\App\Models\User $user = null): array
    {
        $sheet = static::read($path, static::NUMBER_HEADINGS);
        if (! $sheet['headers']) {
            return ['rows' => [], 'errors' => [['line' => 0, 'message' => 'Could not find the "Matric no" heading. Use the downloaded template.']], 'counts' => ['new' => 0, 'changed' => 0, 'same' => 0]];
        }
        $columns = [];
        $errors = [];
        foreach ($scope->courses() as $c) {
            $hs = static::scoreHeaders($c->code.' ');
            if (! in_array($hs[0], $sheet['headers'])) {
                continue;
            }
            $columns[$c->id] = $hs;
        }
        if (! $columns) {
            $errors[] = ['line' => 0, 'message' => 'No course columns matched. Column headings must start with the course code, e.g. "EDU 111 CA".'];
        }
        // A school result officer: values in columns of courses not assigned to them are refused per row.
        $refused = [];
        if ($user?->isSchoolOfficer()) {
            foreach (array_keys($columns) as $courseId) {
                if (! $user->canEnterCourse($scope->school->id, $courseId, $scope->session->id)) {
                    $refused[$courseId] = $columns[$courseId];
                    unset($columns[$courseId]);
                }
            }
            $codes = $scope->courses()->pluck('code', 'id');
            foreach ($sheet['rows'] as $row) {
                foreach ($refused as $courseId => $cols) {
                    $filled = collect($cols)->contains(fn ($h) => ($v = $row['data'][$h] ?? null) !== null && $v !== '' && strtoupper((string) $v) !== 'N/A');
                    if ($filled) {
                        $errors[] = ['line' => $row['line'], 'name' => (string) ($row['data']['Matric no'] ?? $row['data']['Reg no'] ?? ''), 'message' => 'You are not assigned to '.$codes[$courseId].'; this score was not read.'];
                    }
                }
            }
            if (! $columns && $refused) {
                $errors[] = ['line' => 0, 'message' => 'None of the course columns in this file are assigned to you.'];
            }
        }
        $res = static::compare($scope, $sheet['rows'], $columns);
        $res['errors'] = array_merge($errors, $res['errors']);

        return $res;
    }
}

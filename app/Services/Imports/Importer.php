<?php

namespace App\Services\Imports;

use App\Models\User;
use App\Services\Accounts;
use App\Services\ExcelService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One Excel import: download a template → fill it in → upload → preview (create / update / skip /
 * error per row) → save. Nothing is saved until the user confirms the preview, and saving checks every
 * row again inside one database transaction with the same rules as the single "Add" form.
 *
 * A subclass describes one kind of record: its columns, allowed values, row checks, how to find an
 * existing record and how to save one.
 */
abstract class Importer
{
    public const MAX_ROWS = 3000;

    /** Rows below the heading that get the Excel dropdowns. */
    public const DROPDOWN_ROWS = 1000;

    /** For checks across rows of one file (e.g. the same email twice). */
    protected array $seen = [];

    /** Logins created while saving: shown once, offered as a one-time download, never stored. */
    protected array $logins = [];

    /** Login emails to send after the transaction has been committed. */
    protected array $mails = [];

    public function __construct(public User $user, public array $context = []) {}

    /** Short name used in routes and upload_batches.type, e.g. "schools". */
    abstract public static function type(): string;

    /** What one row is, e.g. "Schools". */
    abstract public function title(): string;

    /** Column key => heading. */
    abstract public function headers(): array;

    /** Column key => example value. The example row is ignored if it is uploaded unchanged. */
    abstract public function exampleRow(): array;

    /** Abort with 403 if the user may not import these records (same rule as the single form). */
    abstract public function authorize(): void;

    /**
     * Check one row. Return the cleaned data (with an "_existing" entry holding the matched record or
     * null) and a list of plain-language errors.
     *
     * @return array{0: array, 1: string[]}
     */
    abstract protected function validateRow(array $row): array;

    /** Field label => [current value, new value] for an existing record. */
    abstract protected function compare(mixed $existing, array $data): array;

    /** Create or update one record. May return a login (name, email, password, for) that was created. */
    abstract protected function save(array $data, mixed $existing): ?array;

    /** How the row is named in the preview, e.g. "DPE · Diploma in Physical Education". */
    abstract protected function label(array $data, array $raw): string;

    /** Validation rules for the context (school, curriculum, session…) chosen on the screen. */
    public static function contextRules(): array
    {
        return [];
    }

    /** Column key => allowed values: shown as an Excel dropdown and listed on the hidden "Lists" sheet. */
    public function lists(): array
    {
        return [];
    }

    /** Heading => values listed on the "Lists" sheet for reference only (e.g. programme codes for a comma-separated column). */
    public function referenceLists(): array
    {
        return [];
    }

    /** Extra instruction lines for the top of the template. */
    public function intro(): array
    {
        return [];
    }

    /** The current records as template rows (for "Download current list"), or null if not offered. */
    public function currentRows(): ?array
    {
        return null;
    }

    /**
     * Skip a row that is exactly the template's example row (left in by mistake). Only for imports
     * whose example uses made-up values that cannot be real data.
     */
    public function ignoreExampleRow(): bool
    {
        return true;
    }

    /** True when the template always comes filled in with the current records (no example row). */
    public function alwaysFilled(): bool
    {
        return false;
    }

    /** Does the single form for these records ask for the password again? Then saving the import does too. */
    public function needsPasswordConfirm(): bool
    {
        return false;
    }

    /** True when one row with an error stops the whole file (nothing is saved until every row is correct). */
    public function allOrNothing(): bool
    {
        return false;
    }

    public function schoolId(): ?int
    {
        return null;
    }

    public function fileName(): string
    {
        return static::type().'_template.xlsx';
    }

    /** Required column keys (a missing column stops the whole file). */
    /** Other headings accepted for a column, keyed like headers(): key => [old heading, ...]. */
    public function headerAliases(): array
    {
        return [];
    }

    public function requiredColumns(): array
    {
        return array_keys($this->headers());
    }

    /** A key that must be unique within the file, or null. */
    protected function uniqueKey(array $data): ?string
    {
        return null;
    }

    /** Non-blocking notes for a row (e.g. "GPA will be recalculated for 12 students"). */
    protected function warnings(array $data, mixed $existing): array
    {
        return [];
    }

    /**
     * Checks across all rows (e.g. grading bands must not overlap) and extra items such as courses
     * that would be removed. May turn rows into errors. Returns extras for the preview.
     */
    protected function finalize(array &$rows): array
    {
        return [];
    }

    /** Set-level saving after the rows (e.g. replace a grading scale, remove courses). Returns summary lines. */
    protected function afterSave(array $rows, array $extras): array
    {
        return [];
    }

    // ---------- Template ----------

    public function template(bool $filled = false): Spreadsheet
    {
        $headers = $this->headers();
        $keys = array_keys($headers);
        $rows = ($filled || $this->alwaysFilled()) ? ($this->currentRows() ?? []) : [$this->exampleRow()];

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '-', $this->title()), 0, 31));

        $r = 1;
        ExcelService::cell($sheet, 'A1', $this->title().' — '.config('app.name'));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $lines = array_merge($this->intro(), [
            ($filled || $this->alwaysFilled())
                ? 'These are the current records. Change what you need, add rows below, then upload the file. Rows you do not change are left as they are.'
                : 'Replace the example row (row '.(count($this->intro()) + 7).') with your own rows: one record per row.'.($this->ignoreExampleRow() ? ' The example row is ignored if you leave it unchanged.' : ' Delete the example row if you do not need it.'),
            'Do not change or move the column headings. Where a cell has a dropdown, choose from it.',
            'Upload the file: you will see what will be created, updated or skipped before anything is saved.',
        ]);
        foreach ($lines as $line) {
            $r++;
            ExcelService::cell($sheet, 'A'.$r, $line);
            $sheet->getStyle('A'.$r)->getFont()->getColor()->setRGB('374151');
        }
        $r += 2;
        $headerRow = $r;
        foreach ($keys as $i => $k) {
            ExcelService::cell($sheet, Coordinate::stringFromColumnIndex($i + 1).$r, $headers[$k]);
        }
        $last = Coordinate::stringFromColumnIndex(max(1, count($keys)));
        $style = $sheet->getStyle("A{$r}:{$last}{$r}");
        $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F5130');
        foreach ($rows as $row) {
            $r++;
            foreach ($keys as $i => $k) {
                ExcelService::cell($sheet, Coordinate::stringFromColumnIndex($i + 1).$r, $row[$k] ?? null);
            }
            if (! $filled && ! $this->alwaysFilled()) {
                $sheet->getStyle("A{$r}:{$last}{$r}")->getFont()->setItalic(true)->getColor()->setRGB('6B7280');
            }
        }
        foreach ($keys as $i => $k) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->getColumnDimension($col)->setWidth(max(12, min(45, mb_strlen($headers[$k]) + 4)));
            // Codes, phone numbers and reg numbers stay text when typed (no lost leading zeros).
            $sheet->getStyle($col.':'.$col)->getNumberFormat()->setFormatCode('@');
        }
        $sheet->freezePane('A'.($headerRow + 1));

        $this->addLists($book, $sheet, $keys, $headerRow);
        $book->setActiveSheetIndex(0);

        return $book;
    }

    /** Allowed values go on a hidden "Lists" sheet; data columns get dropdowns that point at them. */
    protected function addLists(Spreadsheet $book, Worksheet $sheet, array $keys, int $headerRow): void
    {
        $lists = array_filter($this->lists(), fn ($v) => ! empty($v));
        $refs = array_filter($this->referenceLists(), fn ($v) => ! empty($v));
        if (! $lists && ! $refs) {
            return;
        }
        $listSheet = $book->createSheet();
        $listSheet->setTitle('Lists');
        $col = 0;
        $headers = $this->headers();
        foreach ($lists as $key => $values) {
            $col++;
            $letter = Coordinate::stringFromColumnIndex($col);
            ExcelService::cell($listSheet, $letter.'1', $headers[$key] ?? $key);
            foreach (array_values($values) as $i => $v) {
                $listSheet->setCellValueExplicit($letter.($i + 2), (string) $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
            $idx = array_search($key, $keys, true);
            if ($idx === false) {
                continue;
            }
            $target = Coordinate::stringFromColumnIndex($idx + 1);
            $dv = new DataValidation;
            $dv->setType(DataValidation::TYPE_LIST)
                ->setErrorStyle(DataValidation::STYLE_STOP)
                ->setAllowBlank(true)
                ->setShowDropDown(true)
                ->setShowErrorMessage(true)
                ->setErrorTitle('Not in the list')
                ->setError('Choose one of the values in the dropdown.')
                ->setFormula1('Lists!$'.$letter.'$2:$'.$letter.'$'.(count($values) + 1));
            $sheet->setDataValidation($target.($headerRow + 1).':'.$target.($headerRow + self::DROPDOWN_ROWS), $dv);
        }
        foreach ($refs as $title => $values) {
            $col++;
            $letter = Coordinate::stringFromColumnIndex($col);
            ExcelService::cell($listSheet, $letter.'1', $title);
            foreach (array_values($values) as $i => $v) {
                $listSheet->setCellValueExplicit($letter.($i + 2), (string) $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $listSheet->getStyle('A1:'.Coordinate::stringFromColumnIndex($col).'1')->getFont()->setBold(true);
        $listSheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    }

    // ---------- Reading ----------

    /**
     * Read the first sheet: find the heading row, map columns by heading, return rows keyed by column key.
     *
     * @return array{rows: array<int, array{line:int, data:array}>, error: ?string}
     */
    public function read(string $path): array
    {
        try {
            $sheet = IOFactory::load($path)->getSheet(0);
        } catch (\Throwable $e) {
            return ['rows' => [], 'error' => 'This file could not be read. Save it as .xlsx, .xls or .csv and try again.'];
        }
        $raw = $sheet->toArray(null, true, false, false);
        $headers = $this->headers();
        $byLabel = [];
        foreach ($headers as $k => $label) {
            $byLabel[mb_strtolower(trim($label))] = $k;
        }
        // Older templates used other headings (e.g. "School code", "Reg no"): accept them too.
        foreach ($headers as $k => $label) {
            $old = strtr(mb_strtolower(trim($label)), ['colleges' => 'schools', 'college' => 'school']);
            $byLabel[$old] ??= $k;
        }
        foreach ($this->headerAliases() as $k => $labels) {
            foreach ((array) $labels as $label) {
                $byLabel[mb_strtolower(trim($label))] ??= $k;
            }
        }
        $firstKey = array_key_first($headers);
        $firsts = array_keys(array_filter($byLabel, fn ($k) => $k === $firstKey));
        $start = null;
        foreach ($raw as $i => $row) {
            foreach ($row as $c) {
                if (is_string($c) && in_array(mb_strtolower(trim($c)), $firsts, true)) {
                    $start = $i;
                    break 2;
                }
            }
        }
        if ($start === null) {
            return ['rows' => [], 'error' => 'The heading "'.reset($headers).'" was not found. Use the downloaded template and keep its headings.'];
        }
        $columns = [];
        foreach ($raw[$start] as $j => $h) {
            $key = $byLabel[mb_strtolower(trim((string) $h))] ?? null;
            if ($key !== null) {
                $columns[$j] = $key;
            }
        }
        $missing = array_diff($this->requiredColumns(), $columns);
        if ($missing) {
            return ['rows' => [], 'error' => 'These columns are missing: '.implode(', ', array_map(fn ($k) => '"'.$headers[$k].'"', $missing)).'. Use the downloaded template.'];
        }
        $rows = [];
        $example = array_map(fn ($v) => (string) $v, $this->exampleRow());
        foreach (array_slice($raw, $start + 1, null, true) as $i => $row) {
            $data = [];
            foreach ($columns as $j => $key) {
                $data[$key] = static::clean($row[$j] ?? null);
            }
            if (collect($data)->filter(fn ($v) => $v !== null)->isEmpty()) {
                continue;
            }
            if ($this->ignoreExampleRow() && ! $this->alwaysFilled() && $example && collect($example)->every(fn ($v, $k) => (string) ($data[$k] ?? '') === $v)) {
                continue; // the example row, left unchanged
            }
            $rows[] = ['line' => $i + 1, 'data' => $data];
            if (count($rows) > self::MAX_ROWS) {
                return ['rows' => [], 'error' => 'A file can have at most '.self::MAX_ROWS.' rows. Split it into smaller files.'];
            }
        }
        if (! $rows) {
            return ['rows' => [], 'error' => 'There are no rows to import below the headings.'];
        }

        return ['rows' => $rows, 'error' => null];
    }

    /** Trim text, undo the quote the app adds before formula-like text, keep whole numbers whole. */
    public static function clean(mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        if (is_float($v) && floor($v) === $v && abs($v) < 1e12) {
            return (string) (int) $v;
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        $v = trim((string) $v);
        if (strlen($v) > 1 && $v[0] === "'" && in_array($v[1], ExcelService::FORMULA_START, true)) {
            $v = substr($v, 1);
        }

        return $v === '' ? null : $v;
    }

    // ---------- Checking ----------

    /**
     * Check every row. Each row gets an action: create, update, skip (no change) or error.
     * Internal: rows keep their cleaned data and matched record for saving.
     */
    protected function evaluate(array $raw): array
    {
        $this->seen = [];
        $firstLine = [];
        $rows = [];
        foreach ($raw as $r) {
            [$data, $errors] = $this->validateRow($r['data']);
            $existing = $data['_existing'] ?? null;
            unset($data['_existing']);
            $key = $errors ? null : $this->uniqueKey($data);
            if ($key !== null) {
                $key = mb_strtolower($key);
                if (isset($firstLine[$key])) {
                    $errors[] = 'Duplicate of row '.$firstLine[$key];
                } else {
                    $firstLine[$key] = $r['line'];
                }
            }
            $row = ['line' => $r['line'], 'label' => $this->label($data, $r['data']), 'raw' => $r['data'], 'data' => $data, 'existing' => $existing, 'changes' => [], 'warnings' => [], 'message' => null];
            if ($errors) {
                $row['action'] = 'error';
                $row['message'] = implode('; ', array_unique($errors));
            } elseif ($existing) {
                $row['changes'] = $this->changeList($this->compare($existing, $data));
                $row['action'] = $row['changes'] ? 'update' : 'skip';
                $row['message'] = $row['changes'] ? null : 'No change';
                $row['warnings'] = $this->warnings($data, $existing);
            } else {
                $row['action'] = 'create';
                $row['warnings'] = $this->warnings($data, null);
            }
            $rows[] = $row;
        }
        $extras = $this->finalize($rows);

        return [$rows, $extras];
    }

    protected function changeList(array $diff): array
    {
        $out = [];
        foreach ($diff as $field => [$old, $new]) {
            if (static::display($old) !== static::display($new)) {
                $out[] = ['field' => $field, 'old' => static::display($old), 'new' => static::display($new)];
            }
        }

        return $out;
    }

    protected static function display(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        if (is_float($v) && floor($v) === $v) {
            return (string) (int) $v;
        }

        return trim((string) ($v ?? ''));
    }

    public static function counts(array $rows): array
    {
        $c = ['create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];
        foreach ($rows as $r) {
            $c[$r['action']]++;
        }

        return $c;
    }

    /** The preview as sent to the browser. */
    public function preview(array $raw): array
    {
        [$rows, $extras] = $this->evaluate($raw);

        return [
            'rows' => array_map(fn ($r) => collect($r)->only(['line', 'label', 'action', 'changes', 'warnings', 'message'])->all(), $rows),
            'counts' => static::counts($rows),
            'extras' => $extras,
            'all_or_nothing' => $this->allOrNothing(),
        ];
    }

    /**
     * Save: check every row again (the data may have changed since the preview), then create and update
     * in one transaction. Rows with errors are skipped. Login emails are sent only after the commit.
     */
    public function commit(array $raw): array
    {
        $this->logins = [];
        $this->mails = [];
        $result = DB::transaction(function () use ($raw) {
            [$rows, $extras] = $this->evaluate($raw);
            if ($this->allOrNothing() && ($bad = collect($rows)->where('action', 'error')->count())) {
                throw \Illuminate\Validation\ValidationException::withMessages(['file' => $bad.' row'.($bad === 1 ? ' has' : 's have').' errors. Nothing was saved: fix every row and upload the file again.']);
            }
            foreach ($rows as $row) {
                if (in_array($row['action'], ['create', 'update'], true)) {
                    if ($login = $this->save($row['data'], $row['existing'])) {
                        $this->logins[] = $login;
                    }
                }
            }
            $notes = $this->afterSave($rows, $extras);

            return ['counts' => static::counts($rows), 'notes' => $notes, 'extras' => $extras];
        });
        foreach ($this->mails as [$user, $password, $school]) {
            Accounts::sendLogin($user, $password, $school);
        }
        $result['logins'] = $this->logins;

        return $result;
    }

    // ---------- Helpers for subclasses ----------

    /** Run Laravel validation rules and return plain-language messages. */
    protected function check(array $data, array $rules, array $messages = [], array $names = []): array
    {
        $v = Validator::make($data, $rules, $messages, $names ?: $this->attributeNames());

        return $v->fails() ? array_values(array_unique($v->errors()->all())) : [];
    }

    /** Field names in messages use the column headings. */
    protected function attributeNames(): array
    {
        return array_map(fn ($h) => preg_replace('/\s*\(.*\)$/', '', $h), $this->headers());
    }

    /** Yes/No cell → true/false; null when blank; 'invalid' when it is something else. */
    protected static function yesNo(?string $v): bool|string|null
    {
        if ($v === null) {
            return null;
        }

        return match (mb_strtolower($v)) {
            'yes', 'y', 'true', '1' => true,
            'no', 'n', 'false', '0' => false,
            default => 'invalid',
        };
    }

    /** Comma-separated list cell → trimmed, upper-cased, unique values. */
    protected static function codeList(?string $v): array
    {
        return collect(preg_split('/[,;]+/', (string) $v))->map(fn ($c) => strtoupper(preg_replace('/\s+/', ' ', trim($c))))->filter()->unique()->values()->all();
    }

    /** Date cell (Excel date number, 2004-05-12 or 12/05/2004) → Y-m-d, or 'invalid'. */
    protected static function date(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_numeric($v)) {
            return XlDate::excelToDateTimeObject((float) $v)->format('Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) {
            return $v;
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        return 'invalid';
    }

    /** Record a value that must be unique within the file; returns the earlier row's label if it is a repeat. */
    protected function seenBefore(string $group, ?string $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $k = mb_strtolower($value);
        if (isset($this->seen[$group][$k])) {
            return $this->seen[$group][$k];
        }
        $this->seen[$group][$k] = $label;

        return null;
    }
}

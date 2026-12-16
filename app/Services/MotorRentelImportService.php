<?php

// app/Services/MotorRentelImportService.php

namespace App\Services;

use App\Models\FormRental;
use App\Models\RentalBrand;         // ⚠ column ឈ្មោះ = brand_name (ប្តូរបើខុស)
use App\Models\User;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlsDate;

/**
 * Import Excel ច្រើន Sheet ក្នុង file តែមួយ
 *
 *  - ១ Sheet = ១ Form  (ឈ្មោះ Sheet = form_rentals.title)
 *  - Row 1  : ក្បាល column  → employee_id + field_label ទាំងអស់នៃ Form (form_rental_fields)
 *  - Row 2+ : ទិន្នន័យ
 *  - Sheet ឈ្មោះ "Instructions" / "README" ត្រូវបានរំលង
 *  - បុគ្គលិកម្នាក់ អាចមានក្នុងច្រើន Sheet → បញ្ចូលគ្នាជា ១ record (form_rental មានច្រើន form)
 */
class MotorRentelImportService
{
    // ឈ្មោះ column ក្នុង Excel សម្រាប់ លេខអត្តសញ្ញាណប័ណ្ណបុគ្គលិក (= users.number_employee). ប្តូរឈ្មោះនេះត្រង់នេះតែមួយកន្លែង
    public const EMP_COLUMN      = 'employee_id';
    private const MAX_ERRORS     = 50;
    private const IGNORED_SHEETS = ['instructions', 'readme', 'lists'];   // Sheet ជំនួយ មិន import

    // ---------- ឈ្មោះ Sheet (Excel: អតិបរមា 31 តួ, គ្មាន [ ] : * ? / \) ----------
    public static function sheetName(string $title): string
    {
        $n = preg_replace('/[\[\]\:\*\?\/\\\\]/u', '', $title);

        return mb_substr(trim($n, " '"), 0, 31);
    }

    /**
     * [ឈ្មោះ sheet (lowercase) => ['name' => ឈ្មោះ sheet, 'form' => FormRental]]
     * ប្រើដូចគ្នាទាំង Template (export) និង Import ដើម្បីឱ្យឈ្មោះត្រូវគ្នាជានិច្ច
     */
    public static function sheetMap(): array
    {
        // ⚠ ចង់ឱ្យតែ Form សកម្ម: បន្ថែម ->where('status', 0)  (ក្នុងបញ្ជី Form status 0 = Active)
        $forms = FormRental::with(['fields' => fn ($q) => $q->orderBy('id')])->orderBy('id')->get();

        $map = [];
        foreach ($forms as $form) {
            $name = self::sheetName((string) $form->title);

            if ($name === '' || isset($map[mb_strtolower($name)])) {      // ទទេ ឬស្ទួន → បន្ថែម -id
                $suffix = '-' . $form->id;
                $name   = mb_substr($name, 0, 31 - mb_strlen($suffix)) . $suffix;
            }

            $map[mb_strtolower($name)] = ['name' => $name, 'form' => $form];
        }

        return $map;
    }

    /** @return array{errors: string[], records: array, not_found: string[]} */
    public function read(UploadedFile $file): array
    {
        $norm     = fn ($s) => mb_strtolower(trim((string) $s));
        $empKey   = $norm(self::EMP_COLUMN);
        $errors   = [];
        $notFound = [];     // បុគ្គលិកក្នុង Excel ដែលរកមិនឃើញក្នុង users.number_employee

        try {
            $sheets = $this->loadSheets($file);
        } catch (\Throwable $e) {
            return $this->fail('Cannot read the file. Please upload a valid .xlsx/.xls file.');
        }

        $map    = self::sheetMap();
        $parsed = [];

        // ---------- ១. ឆែកឈ្មោះ Sheet (= ឈ្មោះ Form) និងឈ្មោះ column ----------
        foreach ($sheets as $sheetName => $rows) {
            $key = $norm($sheetName);

            if (in_array($key, self::IGNORED_SHEETS, true) || $this->isEmptySheet($rows)) {
                continue;
            }

            $entry = $map[$key] ?? null;
            if (!$entry) {
                $errors[] = "Sheet \"{$sheetName}\" does not match any form name.";
                continue;
            }

            $form = $entry['form'];
            if ($form->fields->isEmpty()) {
                $errors[] = "[{$sheetName}] Form has no fields.";
                continue;
            }

            $colIndex = [];
            foreach (($rows[0] ?? []) as $i => $h) {
                $k = $norm($h);
                if ($k === '') continue;
                if (isset($colIndex[$k])) $errors[] = "[{$sheetName}] Duplicate column: " . trim((string) $h);
                $colIndex[$k] = $i;
            }

            if (!isset($colIndex[$empKey])) {
                $errors[] = "[{$sheetName}] Missing column: " . self::EMP_COLUMN;
            }

            $labels = $form->fields->pluck('field_label')->all();
            foreach ($labels as $label) {
                if (!isset($colIndex[$norm($label)])) $errors[] = "[{$sheetName}] Missing column: {$label}";
            }

            $known = array_merge([$empKey], array_map($norm, $labels));
            foreach ($colIndex as $k => $i) {
                if (!in_array($k, $known, true)) $errors[] = "[{$sheetName}] Unknown column: " . trim((string) $rows[0][$i]);
            }

            $parsed[] = ['sheet' => $sheetName, 'form' => $form, 'colIndex' => $colIndex, 'rows' => $rows];
        }

        if (!$parsed && !$errors) {
            return $this->fail('No form sheet found. Name each sheet exactly like a form name.');
        }
        if ($errors) {
            return ['errors' => $this->limit($errors), 'records' => [], 'not_found' => []];
        }

        // ---------- ២. រៀបចំទិន្នន័យ preload ----------
        $allIds = [];
        foreach ($parsed as $p) {
            $col = $p['colIndex'][$empKey];
            foreach (array_slice($p['rows'], 1) as $row) {
                $v = $this->cell($row[$col] ?? null);
                if ($v !== '') $allIds[$v] = true;
            }
        }
        $allIds = array_keys($allIds);

        // employee_id ក្នុង Excel = users.number_employee  →  [number_employee (lower) => users.id]
        $userMap = User::whereIn('number_employee', $allIds)->get(['id', 'number_employee'])
            ->mapWithKeys(fn ($u) => [$norm($u->number_employee) => $u->id])->all();

        // motor_rentels.employee_id រក្សាទុក users.id
        $already = DB::table('motor_rentels')->whereIn('employee_id', array_values($userMap))->whereNull('deleted_at')
            ->pluck('employee_id')->map(fn ($v) => (string) $v)->all();

        // ---------- ៣. ឆែកទិន្នន័យតាម Sheet ----------
        $records = [];   // [employee_id => ['employee_id' => .., 'forms' => [...]]]

        foreach ($parsed as $p) {
            $sheet    = $p['sheet'];
            $form     = $p['form'];
            $colIndex = $p['colIndex'];
            $empCol   = $colIndex[$empKey];
            $options  = $this->optionMap($form, $norm);
            $seen     = [];

            foreach (array_slice($p['rows'], 1, null, true) as $key => $row) {
                if (count(array_filter($row, fn ($c) => trim((string) $c) !== '')) === 0) continue;   // ជួរទទេ

                $line = $key + 1;                              // លេខជួរក្នុង Excel
                $emp  = $this->cell($row[$empCol] ?? null);

                if ($emp === '')            { $errors[] = "[{$sheet}] Row {$line}: employee_id is required."; continue; }
                if (isset($seen[$emp]))     { $errors[] = "[{$sheet}] Row {$line}: employee_id {$emp} is duplicated (first at row {$seen[$emp]})."; continue; }
                $seen[$emp] = $line;

                $uid = $userMap[$norm($emp)] ?? null;
                if (!$uid) {
                    $errors[]        = "[{$sheet}] Row {$line}: employee \"{$emp}\" not found in users (number_employee).";
                    $notFound[$emp]  = true;
                    continue;
                }
                if (in_array((string) $uid, $already, true)) { $errors[] = "[{$sheet}] Row {$line}: employee \"{$emp}\" already exists."; continue; }

                $fields = [];
                foreach ($form->fields as $f) {
                    $raw = $row[$colIndex[$norm($f->field_label)]] ?? null;
                    $val = is_string($raw) ? trim($raw) : $raw;
                    $col = $f->field_label;

                    if ($val === null || $val === '') {
                        if ($f->is_required) $errors[] = "[{$sheet}] Row {$line}, \"{$col}\": required.";
                        $fields[$f->id] = $this->fieldEntry($f, null);   // key = field_id (ដូច store)
                        continue;
                    }

                    $optionId = null;

                    if ($f->field_type === 'number') {
                        if (!is_numeric($val)) { $errors[] = "[{$sheet}] Row {$line}, \"{$col}\": must be a number."; continue; }
                        $val = $this->numberString($val);
                    } elseif ($f->field_type === 'date') {
                        $d = $this->toDate($val);
                        if (!$d) { $errors[] = "[{$sheet}] Row {$line}, \"{$col}\": invalid date (use dd-mm-yyyy)."; continue; }
                        $val = $d;
                    } elseif ($f->field_type === 'select' && !empty($options[$f->id]['byId'])) {
                        // ទទួល ID (ឧ. 2) ឬឈ្មោះ (ឧ. Honda Dream) — ត្រូវតែមានក្នុង options នៃ field នេះ
                        $id = $options[$f->id]['byId'][$this->cell($val)] ?? $options[$f->id]['byName'][$norm($val)] ?? null;
                        if ($id === null) { $errors[] = "[{$sheet}] Row {$line}, \"{$col}\": \"{$val}\" is not a valid ID or name (see sheet Lists)."; continue; }
                        $optionId = $id;                                   // option_id = ID ក្នុង RentalBrand
                        $val      = $options[$f->id]['names'][$id] ?? $val;   // value = ឈ្មោះ (ដូច "BMW Motorrad")
                    } else {
                        $val = $this->cell($val);                          // text: ជា string ជានិច្ច (2023.0 → "2023")
                    }

                    $fields[$f->id] = $this->fieldEntry($f, $val, $optionId);
                }

                // បុគ្គលិកដូចគ្នាក្នុងច្រើន Sheet → បញ្ចូលជា ១ record
                $records[$uid]['user_id']         = $uid;      // users.id (សម្រាប់ motor_rentels.employee_id)
                $records[$uid]['employee_number'] = $emp;      // number_employee ក្នុង Excel
                $records[$uid]['forms'][]         = $this->formEntry($form, $fields);

                if (count($errors) >= self::MAX_ERRORS) break 2;
            }
        }

        return ['errors' => $this->limit($errors), 'records' => array_values($records), 'not_found' => array_map('strval', array_keys($notFound))];
    }

    // ---------- helpers ----------

    /** [ឈ្មោះ sheet => rows[]] — row ជា array លេខរៀង (0-based), ក្រឡាទទេ = null */
    private function loadSheets(UploadedFile $file): array
    {
        $reader = IOFactory::createReaderForFile($file->getRealPath());
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($file->getRealPath());

        $sheets = [];
        foreach ($spreadsheet->getWorksheetIterator() as $ws) {
            $sheets[$ws->getTitle()] = $ws->toArray(null, true, false, false);   // តម្លៃដើម (date = serial)
        }

        return $sheets;
    }

    /**
     * ក្រឡា → string សម្រាប់លេខអត្តសញ្ញាណប័ណ្ណ
     * (Excel ឆ្លើយលេខជា float: 10123456789012 មិនត្រូវក្លាយជា 1.0123456789012E+13)
     */
    private function cell($v): string
    {
        if (is_float($v) && floor($v) == $v) {
            return number_format($v, 0, '', '');
        }

        return trim((string) $v);
    }

    private function isEmptySheet(array $rows): bool
    {
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                if (trim((string) $cell) !== '') return false;
            }
        }

        return true;
    }

    /** ID ជម្រើសរបស់ field ប្រភេទ select (form_rental_fields.options = JSON នៃ ID ក្នុង RentalBrand) */
    public static function optionIds($field): array
    {
        $opts = is_string($field->options) ? json_decode($field->options, true) : ($field->options ?? []);

        return is_array($opts) ? array_values(array_filter($opts, fn ($v) => $v !== null && $v !== '')) : [];
    }

    /** [field_id => ['byId' => [id => id], 'byName' => [ឈ្មោះ(lower) => id]]] ទទួលទាំង ID និងឈ្មោះ */
    private function optionMap(FormRental $form, callable $norm): array
    {
        $map = [];
        foreach ($form->fields->where('field_type', 'select') as $f) {
            $ids = self::optionIds($f);
            $map[$f->id] = ['byId' => [], 'byName' => [], 'names' => []];

            if ($ids) {
                foreach (RentalBrand::whereIn('id', $ids)->get(['id', 'brand_name']) as $b) {
                    $map[$f->id]['byId'][(string) $b->id]               = $b->id;
                    $map[$f->id]['byName'][$norm($b->brand_name)]       = $b->id;
                    $map[$f->id]['names'][$b->id]                       = $b->brand_name;
                }
            }
        }

        return $map;
    }

    // រចនាសម្ព័ន្ធដូច $request->forms ក្នុង store() (តម្លៃទាំងអស់ជា string)
    private function formEntry(FormRental $form, array $fields): array
    {
        return [
            'form_rental_id' => (string) $form->id,
            'form_name'      => $form->title,
            'status'         => 'active',
            'terminate_date' => null,
            'fields'         => $fields,          // key = field_id
        ];
    }

    private function fieldEntry($f, $value, $optionId = null): array
    {
        return [
            'field_id'    => (string) $f->id,
            'field_label' => $f->field_label,
            'option_id'   => $optionId !== null ? (string) $optionId : null,
            'value'       => $value === null ? null : (string) $value,
        ];
    }

    /** លេខ → string (12500.0 → "12500", 12.50 → "12.5") */
    private function numberString($v): string
    {
        if (is_string($v)) return trim($v);

        return rtrim(rtrim(number_format((float) $v, 10, '.', ''), '0'), '.');
    }

    /**
     * បម្លែងតម្លៃកាលបរិច្ឆេទទៅជាទម្រង់ "dd-mm-yyyy" (ឧ. 07-01-2026 = ថ្ងៃទី 7 ខែ 1 ឆ្នាំ 2026)
     * ទទួល៖ DateTimeInterface, Excel serial number, ឬ string (dd-mm-yyyy / d-m-yyyy / dd/mm/yyyy / d/m/yyyy / yyyy-mm-dd)
     */
    private function toDate(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        // ០. បើជា DateTime / Carbon object រួចហើយ
        if ($v instanceof DateTimeInterface) {
            return Carbon::instance($v)->startOfDay()->format('d-m-Y');
        }

        // ១. Excel date serial number (ក្រឡាជា Date)
        if (is_int($v) || is_float($v) || (is_string($v) && is_numeric(trim($v)))) {
            $num = (float) $v;
            if ($num >= 20000 && $num <= 80000) {
                try {
                    // excelToDateTimeObject ប្រើ 1900 date system (បើ Mac ប្រើ 1904 ត្រូវឆែក spreadsheet->getExcelCalendar())
                    $dt = XlsDate::excelToDateTimeObject($num);
                    return Carbon::instance($dt)->startOfDay()->format('d-m-Y');
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        // ២. អក្សរ (ផ្តល់អាទិភាពដល់ "ថ្ងៃ" មុន "ខែ" ជាដាច់ខាត)
        $str = trim((string) $v);
        if ($str === '') {
            return null;
        }

        // បើមានម៉ោងជាប់មកជាមួយ (ឧ. "07-01-2026 00:00:00" ឬ "2026-01-07 10:30:00") យកតែផ្នែកថ្ងៃ
        if (preg_match('/^(\d{1,2}[-\/]\d{1,2}[-\/]\d{4}|\d{4}-\d{1,2}-\d{1,2})/', $str, $m)) {
            $str = $m[1];
        }

        // ធ្វើឱ្យ separator ស្មើគ្នា ដើម្បីងាយផ្ទៀងផ្ទាត់ថ្ងៃ/ខែ
        foreach (['d-m-Y', 'j-n-Y', 'd/m/Y', 'j/n/Y', 'Y-m-d', 'Y/m/d'] as $fmt) {
            try {
                $d = Carbon::createFromFormat('!' . $fmt, $str);
                if ($d && $d->format($fmt) === $str) {
                    return $d->format('d-m-Y');
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    private function limit(array $errors): array
    {
        if (count($errors) > self::MAX_ERRORS) {
            $more   = count($errors) - self::MAX_ERRORS;
            $errors = array_slice($errors, 0, self::MAX_ERRORS);
            $errors[] = "... and {$more} more errors.";
        }

        return $errors;
    }

    private function fail(string $msg): array
    {
        return ['errors' => [$msg], 'records' => [], 'not_found' => []];
    }
}
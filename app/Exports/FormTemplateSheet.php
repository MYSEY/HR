<?php

// app/Exports/FormTemplateSheet.php

namespace App\Exports;

use App\Models\FormRental;
use App\Services\MotorRentelImportService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class FormTemplateSheet implements FromArray, WithTitle, ShouldAutoSize, WithStyles
{
    private const LAST_ROW = 1000;

    public function __construct(
        private string $sheetName,
        private FormRental $form,
        private ListsSheet $lists
    ) {}

    public function title(): string
    {
        return $this->sheetName;
    }

    // Row 1 = ក្បាល column តែប៉ុណ្ណោះ
    public function array(): array
    {
        return [
            array_merge([MotorRentelImportService::EMP_COLUMN], $this->form->fields->pluck('field_label')->all()),
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $last = self::LAST_ROW;

        // Column A = Text (រក្សាលេខសូន្យខាងមុខនៃលេខអត្តសញ្ញាណប័ណ្ណ)
        $sheet->getStyle("A2:A{$last}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $this->note($sheet, 'A1', 'Staff ID card number (users.number_employee). Column is Text.');

        foreach ($this->form->fields->values() as $i => $f) {
            $col   = Coordinate::stringFromColumnIndex($i + 2);
            $range = "{$col}2:{$col}{$last}";

            $hint = ($f->is_required ? 'Required. ' : 'Optional. ');

            switch ($f->field_type) {
                case 'date':
                    // Text: ការពារ Excel បកថ្ងៃ/ខែ ខុស (07-01-2026 ក្លាយជា 1 កក្កដា តាម locale US)
                    $sheet->getStyle($range)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
                    $hint .= 'Date. Type as text dd-mm-yyyy. Example: 07-01-2026 (7 January 2026).';
                    break;

                case 'number':
                    $hint .= 'Number only. Example: 12500';
                    break;

                case 'select':
                    $sheet->getStyle($range)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
                    $hint .= "Select: type the name or the ID. See sheet 'Lists'.";

                    if ($listRange = $this->lists->rangeFor($this->sheetName, $f->id)) {
                        $v = new DataValidation();
                        $v->setType(DataValidation::TYPE_LIST)
                            ->setErrorStyle(DataValidation::STYLE_INFORMATION)   // អនុញ្ញាតវាយ ID ក៏បាន
                            ->setAllowBlank(true)
                            ->setShowDropDown(false)                            // false = បង្ហាញព្រួញ dropdown
                            ->setShowInputMessage(true)
                            ->setPromptTitle($f->field_label)
                            ->setPrompt('Choose a name, or type the ID (see sheet Lists).')
                            ->setFormula1($listRange);
                        $sheet->setDataValidation($range, $v);
                    }
                    break;

                default:
                    $sheet->getStyle($range)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
                    $hint .= 'Text.';
            }

            $this->note($sheet, "{$col}1", $hint);
        }

        $sheet->freezePane('A2');

        return [
            1 => [
                'font' => ['bold' => true],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'F5E1E2']],
            ],
        ];
    }

    // Comment លើក្បាល column ពន្យល់ប្រភេទ និងទម្រង់
    private function note(Worksheet $sheet, string $cell, string $text): void
    {
        $c = $sheet->getComment($cell);
        $c->getText()->createTextRun($text);
        $c->setWidth('240px')->setHeight('70px');
    }
}
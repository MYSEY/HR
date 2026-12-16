<?php

// app/Exports/InstructionsSheet.php

namespace App\Exports;

use App\Services\MotorRentelImportService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithTitle;

class InstructionsSheet implements FromArray, WithTitle, WithColumnWidths
{
    public function title(): string
    {
        return 'Instructions';
    }

    public function columnWidths(): array
    {
        return ['A' => 110];
    }

    public function array(): array
    {
        return array_map(fn ($t) => [$t], [
            'How to use this file',
            '',
            '• Each sheet is one form. The sheet name is the form name - do not rename it.',
            '• Row 1 = column names (' . MotorRentelImportService::EMP_COLUMN . ' + the form fields). Do not rename, add or remove columns.',
            '• ' . MotorRentelImportService::EMP_COLUMN . ' = the staff ID card number (users.number_employee). Format the column as Text to keep leading zeros. One employee can appear once per sheet, and in several sheets.',
            '• Row 2 and below = data.',
            '• Delete the sheets of forms you do not need. The "Instructions" and "Lists" sheets are ignored by the import.',
            '• Number fields: numbers only (e.g. 12500).',
            '• Date fields: Excel date or text dd-mm-yyyy. Example: 20-10-2026.',
            "• Select fields (e.g. Motorcycle Brand): pick from the dropdown, or type the name or the ID. All allowed values and IDs are listed in sheet 'Lists'.",
            '• Required fields must not be empty. If any row has an error, nothing is imported.',
        ]);
    }
}
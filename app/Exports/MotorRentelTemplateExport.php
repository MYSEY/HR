<?php

// app/Exports/MotorRentelTemplateExport.php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Template Excel: ១ Sheet ក្នុង ១ Form + "Lists" (ID/ឈ្មោះ RentalBrand) + "Instructions" (Sheet ទាំងពីរត្រូវរំលងពេល import) */
class MotorRentelTemplateExport implements WithMultipleSheets
{
    /** @param array $entries [['name' => ឈ្មោះ sheet, 'form' => FormRental], ...] */
    public function __construct(private array $entries) {}

    public function sheets(): array
    {
        $lists  = new ListsSheet($this->entries);
        $sheets = array_map(fn ($e) => new FormTemplateSheet($e['name'], $e['form'], $lists), $this->entries);

        if ($lists->hasData()) {
            $sheets[] = $lists;
        }
        $sheets[] = new InstructionsSheet();

        return $sheets;
    }
}
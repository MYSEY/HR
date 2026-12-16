<?php

// app/Exports/ListsSheet.php

namespace App\Exports;

use App\Models\RentalBrand;
use App\Services\MotorRentelImportService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Sheet "Lists": បញ្ជី ID + ឈ្មោះ ពី RentalBrand សម្រាប់ field ប្រភេទ select នៃ Form នីមួយៗ
 * (អ្នកបំពេញអាចវាយ ID ឬឈ្មោះក៏បាន; ក្នុង Sheet Form មាន dropdown ចង្អុលមក Sheet នេះ)
 */
class ListsSheet implements FromArray, WithTitle, ShouldAutoSize, WithStyles
{
    private array $rows   = [['Form (Sheet)', 'Field', 'ID', 'Name']];
    private array $ranges = [];   // [sheetName => [field_id => "'Lists'!$D$2:$D$5"]]

    public function __construct(array $entries)
    {
        $r = 2;

        foreach ($entries as $e) {
            foreach ($e['form']->fields->where('field_type', 'select') as $f) {
                $ids = MotorRentelImportService::optionIds($f);
                if (!$ids) continue;

                $brands = RentalBrand::whereIn('id', $ids)->orderBy('id')->get(['id', 'brand_name']);
                if ($brands->isEmpty()) continue;

                $start = $r;
                foreach ($brands as $b) {
                    $this->rows[] = [$e['name'], $f->field_label, $b->id, $b->brand_name];
                    $r++;
                }

                $this->ranges[$e['name']][$f->id] = "'Rental Brands'!\$D\$" . $start . ':$D$' . ($r - 1);
            }
        }
    }

    public function hasData(): bool
    {
        return count($this->rows) > 1;
    }

    public function rangeFor(string $sheetName, int $fieldId): ?string
    {
        return $this->ranges[$sheetName][$fieldId] ?? null;
    }

    public function title(): string
    {
        return 'Rental Brands';
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => [
                'font' => ['bold' => true],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'E5EDF7']],
            ],
        ];
    }
}
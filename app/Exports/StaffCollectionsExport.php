<?php

namespace App\Exports;

use App\Filament\Pages\StaffCollectionsReport;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;

class StaffCollectionsExport implements FromArray, ShouldAutoSize, WithHeadings, WithStrictNullComparison
{
    /** @param  array{rows: iterable<array<string, mixed>>, totals: array<string, int|float>}  $report */
    public function __construct(private array $report) {}

    public function headings(): array
    {
        return [__('staff_collections.columns.name'), ...array_map(fn ($c) => __("staff_collections.columns.{$c}"), StaffCollectionsReport::COLUMNS)];
    }

    public function array(): array
    {
        $line = fn (string $name, array $row) => [$name, ...array_map(fn ($c) => $row[$c], StaffCollectionsReport::COLUMNS)];

        return [
            ...collect($this->report['rows'])->map(fn ($row) => $line($row['name'], $row))->values(),
            $line(__('staff_collections.all_staff'), $this->report['totals']),
        ];
    }
}

<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ConsignmentWorksheetReader
{
    public function rows(Worksheet $sheet): array
    {
        $lastRow = 1;
        $lastColumn = 1;

        // Worksheet dimensions can include thousands of formatted but empty columns.
        foreach ($sheet->getCellCollection()->getCoordinates() as $address) {
            $value = $sheet->getCell($address)->getValue();
            if ($value === null || $value === '') {
                continue;
            }
            [$column, $row] = Coordinate::coordinateFromString($address);
            $lastRow = max($lastRow, $row);
            $lastColumn = max($lastColumn, Coordinate::columnIndexFromString($column));
        }

        if ($lastRow > 5000) {
            throw new \RuntimeException('A sheet may contain at most 5,000 rows.');
        }
        if ($lastRow * $lastColumn > 250000) {
            throw new \RuntimeException('This sheet covers too many cells. Remove unrelated columns or split it into smaller files.');
        }

        return $sheet->rangeToArray('A1:'.Coordinate::stringFromColumnIndex($lastColumn).$lastRow, '', true, true, true);
    }
}

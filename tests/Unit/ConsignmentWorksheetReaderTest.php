<?php

namespace Tests\Unit;

use App\Services\ConsignmentWorksheetReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;

class ConsignmentWorksheetReaderTest extends TestCase
{
    private Spreadsheet $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->book = new Spreadsheet();
    }

    protected function tearDown(): void
    {
        $this->book->disconnectWorksheets();
        parent::tearDown();
    }

    public function test_ignores_inflated_blank_dimensions_without_creating_cells(): void
    {
        $sheet = $this->book->getActiveSheet();
        $sheet->setCellValue('A1', 'HAWB');
        $sheet->setCellValue('K203', 'Last parcel');
        $sheet->getStyle('XET203')->getFont()->setBold(true);
        $before = count($sheet->getCellCollection()->getCoordinates());
        $rows = (new ConsignmentWorksheetReader())->rows($sheet);
        $this->assertCount(203, $rows);
        $this->assertCount(11, $rows[1]);
        $this->assertSame('Last parcel', $rows[203]['K']);
        $this->assertSame('', $rows[2]['A']);
        $this->assertSame($before, count($sheet->getCellCollection()->getCoordinates()));
    }

    public function test_preserves_existing_conversion_formatting_formulas_and_zero(): void
    {
        $sheet = $this->book->getActiveSheet();
        $sheet->setCellValue('A1', 'Phone');
        $sheet->setCellValue('A3', 972827372);
        $sheet->getStyle('A3')->getNumberFormat()->setFormatCode('0000000000');
        $sheet->setCellValue('B3', 0);
        $sheet->setCellValue('C3', '=2*3.5');
        $this->assertSame($sheet->toArray('', true, true, true), (new ConsignmentWorksheetReader())->rows($sheet));
    }

    public function test_rejects_excess_rows_before_expanding_range(): void
    {
        $this->book->getActiveSheet()->setCellValue('A5001', 'Too far');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('5,000 rows');
        (new ConsignmentWorksheetReader())->rows($this->book->getActiveSheet());
    }

    public function test_rejects_genuinely_wide_data_instead_of_silently_dropping_it(): void
    {
        $this->book->getActiveSheet()->setCellValue('XET203', 'Actual data');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too many cells');
        (new ConsignmentWorksheetReader())->rows($this->book->getActiveSheet());
    }
}

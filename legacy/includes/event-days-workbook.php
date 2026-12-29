<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Event registrations as one Excel file with a sheet for each event day
|--------------------------------------------------------------------------
| Used by event-report.php (?export=xlsx). A CSV file can only hold one
| sheet, so the days are kept apart in an Excel workbook: a Summary sheet,
| then one sheet per day with only that day's people.
*/

require_once __DIR__ . '/enterprise-data.php';

if (!function_exists('edw_build')) {

    /** Sheet name for a day (Y-m-d); '' = registrations saved without a day. */
    function edw_sheet_name(string $day): string
    {
        return $day === '' ? 'No day set' : date('D j M Y', strtotime($day));
    }

    /**
     * Write rows starting at $row. Text is stored as text, so phone numbers keep
     * their first 0 or + and nothing typed by an attendee can run as a formula.
     */
    function edw_put(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $row, array $lines): int
    {
        foreach ($lines as $line) {
            foreach (array_values($line) as $i => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $number = is_int($value) || is_float($value);
                $sheet->setCellValueExplicit([$i + 1, $row], $number ? $value : (string)$value, $number ? 'n' : 's');
            }
            $row++;
        }

        return $row;
    }

    /** Bold white-on-orange heading row, as in the upload templates. */
    function edw_heading(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $row, int $columns): void
    {
        $sheet->getStyle([1, $row, $columns, $row])->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'C2410C']],
            'alignment' => ['vertical' => 'center', 'wrapText' => true],
        ]);
    }

    /**
     * $details = [[label, value], ...]; $figures = [day => summarise() result];
     * $totals = summarise() result for every day; $columns = [heading => width];
     * $people = [day => [[cell, ...], ...]], one sheet for each entry.
     */
    function edw_build(string $title, array $details, array $figures, array $totals, array $columns, array $people): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $line = static fn(string $label, array $s): array => [$label, $s['registered'], $s['attended'], $s['no_show'], $s['pending'], $s['cancelled'], $s['rate'],
            $s['checked_in'], $s['said_yes'], $s['said_no'], $s['no_answer'], $s['pwd'], $s['refugee'], $s['photo_consent']];
        $figureHead = ['Day', 'Registered', 'Attended', 'No show', 'Awaiting outcome', 'Cancelled', 'Attendance rate %', 'Arrived (QR check-in)', 'Said attending', 'Said not attending', 'No answer', 'PWD', 'Refugees', 'Photo consent'];

        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Summary');
        $row = edw_put($sheet, 1, [[$title], ...$details]) + 1;
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle([1, 2, 1, $row])->getFont()->setBold(true);
        edw_heading($sheet, $row, count($figureHead));
        $row = edw_put($sheet, $row, [$figureHead]);
        foreach ($figures as $day => $s) {
            $row = edw_put($sheet, $row, [$line(edw_sheet_name((string)$day), $s)]);
        }
        edw_put($sheet, $row, [$line('Total', $totals)]);
        $sheet->getStyle([1, $row, count($figureHead), $row])->getFont()->setBold(true);
        $sheet->getColumnDimension('A')->setWidth(22);
        for ($c = 2; $c <= count($figureHead); $c++) {
            $sheet->getColumnDimensionByColumn($c)->setWidth(13);
        }

        foreach ($people as $day => $rows) {
            $day = (string)$day;
            $s = $figures[$day];
            $sheet = $book->createSheet()->setTitle(edw_sheet_name($day));
            edw_put($sheet, 1, [
                [$title],
                [$day === '' ? 'Registrations without an event day' : date('l, j F Y', strtotime($day))],
                ["Registered: {$s['registered']}   Attended: {$s['attended']}   No show: {$s['no_show']}   Awaiting outcome: {$s['pending']}   Cancelled: {$s['cancelled']}"],
            ]);
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
            $sheet->getStyle('A2')->getFont()->setBold(true);
            edw_heading($sheet, 5, count($columns));
            $next = edw_put($sheet, 5, [array_keys($columns), ...$rows]);
            if ($rows) {
                $sheet->setAutoFilter([1, 5, count($columns), $next - 1]);
            } else {
                edw_put($sheet, 6, [['', 'Nobody is on the list for this day.']]);
            }
            $sheet->freezePane('C6');
            foreach (array_values($columns) as $i => $width) {
                $sheet->getColumnDimensionByColumn($i + 1)->setWidth($width);
            }
            $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
            $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(5, 5);
        }
        $book->setActiveSheetIndex(0);

        return $book;
    }

    /** Send the workbook as a download. */
    function edw_send(\PhpOffice\PhpSpreadsheet\Spreadsheet $book, string $name): never
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'edw');
        try {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($file);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $name . '.xlsx"');
            header('Content-Length: ' . filesize($file));
            header('Cache-Control: no-store');
            readfile($file);
        } finally {
            @unlink($file);
        }
        exit;
    }
}

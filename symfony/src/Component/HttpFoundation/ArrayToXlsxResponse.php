<?php

namespace App\Component\HttpFoundation;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads a list of associative arrays as an Excel file: the keys of the
 * first row are the headers. CSV files open badly on some computers (encoding,
 * separator), an .xlsx opens everywhere.
 *
 * Every cell is written as a string, never as a formula: values come from
 * user data (names, emails), and a leading "=" must not run in the reader's
 * spreadsheet. It also keeps NIVOLs with leading zeros intact.
 */
class ArrayToXlsxResponse extends Response
{
    public function __construct(array $rows, string $filename, ?array $headers = null, int $status = Response::HTTP_OK)
    {
        parent::__construct($this->toXlsx($rows, $headers), $status, [
            'Expires'             => 'Tue, 10 Jul 1984 04:37:00 GMT',
            'Cache-Control'       => 'max-age=0, no-cache, must-revalidate, proxy-revalidate',
            'Last-Modified'       => gmdate('D, d M Y H:i:s'),
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $this->fallback($filename)),
        ]);
    }

    private function toXlsx(array $rows, ?array $headers) : string
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();

        $headers = $headers ?? ($rows ? array_keys(reset($rows)) : []);

        foreach (array_values($headers) as $column => $header) {
            $sheet->setCellValueExplicit([$column + 1, 1], (string) $header, DataType::TYPE_STRING);
        }

        $line = 2;
        foreach ($rows as $row) {
            foreach (array_values($row) as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $line], (string) $value, DataType::TYPE_STRING);
            }
            $line++;
        }

        if ($headers) {
            $last = Coordinate::stringFromColumnIndex(count($headers));
            $sheet->getStyle(sprintf('A1:%s1', $last))->getFont()->setBold(true);
            $sheet->freezePane('A2');
            $sheet->setAutoFilter(sprintf('A1:%s%d', $last, max(1, $line - 1)));
            for ($column = 1; $column <= count($headers); $column++) {
                $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
            }
        }

        $stream = fopen('php://memory', 'r+');
        (new Xlsx($spreadsheet))->save($stream);
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        $spreadsheet->disconnectWorksheets();

        return $content;
    }

    private function fallback(string $filename) : string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $filename) ?: 'export.xlsx';

        return preg_replace('/[^A-Za-z0-9._-]+/', '_', $ascii);
    }
}

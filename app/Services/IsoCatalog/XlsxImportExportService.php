<?php

namespace App\Services\IsoCatalog;

use App\User;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/** M12.5 strict Open XML XLSX import/export. First row = headers. */
class XlsxImportExportService extends AbstractImportExportService
{
    public function import(string $filePath, int $moduleId, int $editionId, User $actor): ImportResult
    {
        $this->assertImportPermission($actor);
        if (!is_file($filePath)) return new ImportResult(0, 0, null, true, 0, Str::uuid()->toString(), 'XLSX file not found.');
        if (filesize($filePath) > self::MAX_BYTES) return new ImportResult(0, 0, null, true, 0, Str::uuid()->toString(), 'Max 10 MB per file.');
        // R1 file validation: strict Open XML; detected MIME, not just extension.
        $mime = @mime_content_type($filePath) ?: '';
        if ($mime !== '' && !in_array($mime, ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'], true)) return new ImportResult(0, 0, null, true, 0, Str::uuid()->toString(), 'Invalid XLSX MIME type.');
        $importId = Str::uuid()->toString();
        try {
            $reader = new XlsxReader(); $reader->setReadDataOnly(true); $spreadsheet = $reader->load($filePath);
            $sheet = $spreadsheet->getSheet(0); $matrix = $sheet->toArray('', true, true, false);
        } catch (\Throwable $e) { return new ImportResult(0, 0, null, true, 0, $importId, 'Invalid XLSX: ' . $e->getMessage()); }
        if (!$matrix) return new ImportResult(0, 0, null, true, 0, $importId, 'XLSX has no header.');
        $header = array_map(fn ($v) => trim((string) $v), array_shift($matrix)); $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        $rows = [];
        foreach ($matrix as $values) {
            if (count($values) !== count($header)) { $rows[] = ['__malformed_row' => true]; continue; }
            $row = array_combine($header, array_map(fn ($v) => $v === null ? '' : $v, $values)); if ($row !== []) $rows[] = $row;
        }
        if (count($rows) > self::MAX_ROWS) return new ImportResult(0, count($rows), null, true, count($rows), $importId, 'Max 5,000 rows per import.');
        return $this->processRows($rows, $moduleId, $editionId, $actor, $importId);
    }

    public function export(int $moduleId, int $editionId, User $actor): string
    {
        $this->assertExportPermission($actor);
        $fields = $this->fieldsFor($moduleId, $editionId); $headers = $this->headers($fields); $rows = $this->exportRows($moduleId, $editionId, $actor, $fields);
        $spreadsheet = new Spreadsheet(); $sheet = $spreadsheet->getActiveSheet(); $sheet->setTitle('iso-records');
        foreach ($headers as $col => $value) $sheet->setCellValue(Coordinate::stringFromColumnIndex($col + 1) . '1', $value);
        $r = 2;
        foreach ($rows as $row) { foreach ($headers as $c => $h) $sheet->setCellValue(Coordinate::stringFromColumnIndex($c + 1) . $r, $row[$h] ?? ''); $r++; }
        $dir = $this->exportDir('xlsx'); $path = $dir . DIRECTORY_SEPARATOR . 'iso-records-' . Str::uuid() . '.xlsx';
        (new XlsxWriter($spreadsheet))->save($path); return $path;
    }
}

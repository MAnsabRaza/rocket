<?php

namespace App\Services\IsoCatalog;

use App\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** M12.5 CSV import/export. UTF-8 BOM, comma, double-quote. */
class CsvImportExportService extends AbstractImportExportService
{
    public function import(string $filePath, int $moduleId, int $editionId, User $actor): ImportResult
    {
        $this->assertImportPermission($actor);
        if (!is_file($filePath)) return new ImportResult(0, 0, null, true, 0, Str::uuid()->toString(), 'CSV file not found.');
        if (filesize($filePath) > self::MAX_BYTES) return new ImportResult(0, 0, null, true, 0, Str::uuid()->toString(), 'Max 10 MB per file.');
        // R1 file validation: detected MIME, not just extension.
        $mime = @mime_content_type($filePath) ?: '';
        if ($mime !== '' && !in_array($mime, ['text/csv', 'text/plain', 'application/vnd.ms-excel', 'application/csv'], true)) return new ImportResult(0, 0, null, true, 0, Str::uuid()->toString(), 'Invalid CSV MIME type.');
        $importId = Str::uuid()->toString();
        [$header, $rows] = $this->readCsv($filePath);
        if ($header === null) return new ImportResult(0, 0, null, true, 0, $importId, 'CSV has no header.');
        if (count($rows) > self::MAX_ROWS) return new ImportResult(0, count($rows), null, true, count($rows), $importId, 'Max 5,000 rows per import.');
        return $this->processRows($rows, $moduleId, $editionId, $actor, $importId);
    }

    public function export(int $moduleId, int $editionId, User $actor): string
    {
        $this->assertExportPermission($actor);
        $fields = $this->fieldsFor($moduleId, $editionId);
        $headers = $this->headers($fields);
        $rows = $this->exportRows($moduleId, $editionId, $actor, $fields);
        $dir = $this->exportDir('csv'); $path = $dir . DIRECTORY_SEPARATOR . 'iso-records-' . Str::uuid() . '.csv';
        $stream = fopen($path, 'w+b'); fwrite($stream, "\xEF\xBB\xBF"); fputcsv($stream, $headers);
        foreach ($rows as $row) { $line = []; foreach ($headers as $h) $line[] = $row[$h] ?? ''; fputcsv($stream, $line); }
        fclose($stream); return $path;
    }

    /** @return array{0: array<int,string>|null, 1: array<int,array<string,mixed>>} */
    private function readCsv(string $filePath): array
    {
        $handle = fopen($filePath, 'rb'); if (!$handle) return [null, []];
        $first = fgets($handle); if ($first === false) { fclose($handle); return [null, []]; }
        rewind($handle);
        // UTF-8 BOM detection on first bytes.
        $bom = fread($handle, 3); rewind($handle); if ($bom === "\xEF\xBB\xBF") fseek($handle, 3);
        $header = fgetcsv($handle); if (!$header) { fclose($handle); return [null, []]; }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); $header = array_map('trim', $header);
        $rows = []; $index = 0;
        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null]) { $index++; continue; }
            if (count($values) !== count($header)) { $rows[] = ['__malformed_row' => true]; $index++; continue; }
            $rows[] = array_combine($header, $values); $index++;
        }
        fclose($handle); return [$header, $rows];
    }
}

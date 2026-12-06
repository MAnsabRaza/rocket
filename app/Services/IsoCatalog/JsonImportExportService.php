<?php

namespace App\Services\IsoCatalog;

use App\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** M12.5 JSON import/export. Array of objects keyed by technical_key. */
class JsonImportExportService extends AbstractImportExportService
{
    public function import(string $jsonContent, int $moduleId, int $editionId, User $actor): ImportResult
    {
        $this->assertImportPermission($actor);
        $importId = Str::uuid()->toString();
        if (strlen($jsonContent) > self::MAX_BYTES) return new ImportResult(0, 0, null, true, 0, $importId, 'Max 10 MB per file.');
        $decoded = json_decode($jsonContent, true);
        if (!is_array($decoded)) return new ImportResult(0, 0, null, true, 0, $importId, 'JSON must be an array of objects.');
        // Array of objects; allow `technical_key` inside each object. Reject scalar list.
        $rows = [];
        foreach ($decoded as $item) { if (!is_array($item)) { $rows[] = ['__malformed_row' => true]; continue; } $rows[] = $item; }
        if (count($rows) > self::MAX_ROWS) return new ImportResult(0, count($rows), null, true, count($rows), $importId, 'Max 5,000 rows per import.');
        return $this->processRows($rows, $moduleId, $editionId, $actor, $importId);
    }

    public function export(int $moduleId, int $editionId, User $actor): string
    {
        $this->assertExportPermission($actor);
        $fields = $this->fieldsFor($moduleId, $editionId); $headers = $this->headers($fields); $rows = $this->exportRows($moduleId, $editionId, $actor, $fields);
        $out = [];
        foreach ($rows as $row) {
            $obj = ['technical_key' => $row['technical_key']];
            foreach ($headers as $h) if ($h !== 'technical_key') $obj[$h] = $row[$h] ?? '';
            $out[] = $obj;
        }
        $dir = $this->exportDir('json'); $path = $dir . DIRECTORY_SEPARATOR . 'iso-records-' . Str::uuid() . '.json';
        File::put($path, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)); return $path;
    }
}

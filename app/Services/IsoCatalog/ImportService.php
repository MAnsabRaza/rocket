<?php

namespace App\Services\IsoCatalog;

use App\User;

/** M12.5 import facade. CSV/XLSX/JSON; no silent failures. */
class ImportService
{
    public function import(string $format, string $filePathOrContent, int $moduleId, int $editionId, User $actor): ImportResult
    {
        return match (strtolower($format)) {
            'csv' => app(CsvImportExportService::class)->import($filePathOrContent, $moduleId, $editionId, $actor),
            'xlsx' => app(XlsxImportExportService::class)->import($filePathOrContent, $moduleId, $editionId, $actor),
            'json' => app(JsonImportExportService::class)->import($filePathOrContent, $moduleId, $editionId, $actor),
            default => throw new \InvalidArgumentException('Unsupported import format; use csv, xlsx, or json.'),
        };
    }
}

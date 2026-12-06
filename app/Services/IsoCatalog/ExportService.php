<?php

namespace App\Services\IsoCatalog;

use App\User;
use Illuminate\Support\Facades\Schema;

/** M12.5 export facade. CSV/XLSX/JSON, scoped, round-trip headers. */
class ExportService
{
    public function export(string $format, int $moduleId, int $editionId, User $actor): string
    {
        return match (strtolower($format)) {
            'csv' => app(CsvImportExportService::class)->export($moduleId, $editionId, $actor),
            'xlsx' => app(XlsxImportExportService::class)->export($moduleId, $editionId, $actor),
            'json' => app(JsonImportExportService::class)->export($moduleId, $editionId, $actor),
            default => throw new \InvalidArgumentException('Unsupported export format; use csv, xlsx, or json.'),
        };
    }
}

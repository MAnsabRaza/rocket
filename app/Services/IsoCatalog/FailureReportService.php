<?php

namespace App\Services\IsoCatalog;

use Illuminate\Support\Facades\File;

/** Writes failure_report.csv (row_number,technical_key,rule_id,expected_value,actual_value,error_message). */
class FailureReportService
{
    public const COLUMNS = ['row_number', 'technical_key', 'rule_id', 'expected_value', 'actual_value', 'error_message'];

    /** @param array<int, array<string, mixed>> $failures */
    public function generate(string $importId, array $failures): string
    {
        $dir = storage_path('app/imports');
        if (!is_dir($dir)) File::makeDirectory($dir, 0755, true, true);
        $path = $dir . DIRECTORY_SEPARATOR . 'failure_report_' . $importId . '.csv';
        $stream = fopen($path, 'w+b');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, self::COLUMNS);
        foreach ($failures as $failure) {
            fputcsv($stream, [
                $failure['row_number'] ?? 0,
                $failure['technical_key'] ?? '',
                $failure['rule_id'] ?? 'unknown',
                $this->scalar($failure['expected_value'] ?? null),
                $this->scalar($failure['actual_value'] ?? null),
                $failure['error_message'] ?? '',
            ]);
        }
        fclose($stream);
        return $path;
    }

    private function scalar($value): string
    {
        if ($value === null) return '';
        if (is_bool($value)) return $value ? 'true' : 'false';
        if (is_array($value)) return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return (string) $value;
    }
}

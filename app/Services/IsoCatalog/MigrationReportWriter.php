<?php

namespace App\Services\IsoCatalog;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use RuntimeException;

/**
 * M14.1 shared export writer for classification, dry-run and failed-record
 * reports. It writes files under storage/app/reports/migration and never
 * touches the database.
 */
class MigrationReportWriter
{
    public function __construct(private ?string $directory = null) {}

    /**
     * @param array<int, string> $columns
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $summary
     */
    public function write(string $reportId, string $title, array $columns, array $rows, string $format,
                          array $summary = [], array $notes = []): string
    {
        $format = strtolower($format);
        if (!in_array($format, ['csv', 'xlsx', 'pdf'], true)) {
            throw new RuntimeException("Unsupported migration report format: {$format}");
        }

        $directory = $this->directory ?: storage_path(config('iso_catalog_migration.report_path', 'app/reports/migration'));
        File::ensureDirectoryExists($directory, 0775, true);
        $base = $this->safeName($reportId) . '-' . date('Ymd_His') . '-' . Str::lower(Str::random(6));

        return match ($format) {
            'csv' => $this->writeCsv($directory, $base, $columns, $rows),
            'xlsx' => $this->writeXlsx($directory, $base, $title, $columns, $rows, $summary),
            'pdf' => $this->writePdf($directory, $base, $title, $columns, $rows, $summary, $notes),
        };
    }

    /** @param array<int, string> $columns @param array<int, array<string, mixed>> $rows */
    private function writeCsv(string $directory, string $base, array $columns, array $rows): string
    {
        $path = $directory . DIRECTORY_SEPARATOR . $base . '.csv';
        $stream = fopen($path, 'w+b');
        if ($stream === false) {
            throw new RuntimeException("Unable to create migration CSV at {$path}");
        }

        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $columns);
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $column) {
                $line[] = $this->cell($row[$column] ?? null);
            }
            fputcsv($stream, $line);
        }
        fclose($stream);

        return $path;
    }

    /** @param array<int, string> $columns @param array<int, array<string, mixed>> $rows @param array<string, mixed> $summary */
    private function writeXlsx(string $directory, string $base, string $title, array $columns, array $rows, array $summary): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($this->sheetTitle($title));
        $sheet->fromArray($columns, null, 'A1');
        $line = 2;
        foreach ($rows as $row) {
            $values = [];
            foreach ($columns as $column) {
                $values[] = $this->cell($row[$column] ?? null);
            }
            $sheet->fromArray($values, null, 'A' . $line);
            $line++;
        }
        foreach (range('A', $sheet->getHighestColumn()) as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        if ($summary) {
            $summarySheet = $spreadsheet->createSheet();
            $summarySheet->setTitle('Summary');
            $summarySheet->fromArray(['Metric', 'Value'], null, 'A1');
            $line = 2;
            foreach ($summary as $key => $value) {
                $summarySheet->fromArray([(string) $key, $this->cell($value)], null, 'A' . $line);
                $line++;
            }
            $summarySheet->getColumnDimension('A')->setAutoSize(true);
            $summarySheet->getColumnDimension('B')->setAutoSize(true);
        }

        $path = $directory . DIRECTORY_SEPARATOR . $base . '.xlsx';
        (new XlsxWriter($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    /**
     * @param array<int, string> $columns
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $summary
     * @param array<int, string> $notes
     */
    private function writePdf(string $directory, string $base, string $title, array $columns, array $rows,
                             array $summary, array $notes): string
    {
        $tmp = storage_path('app/mpdf_tmp');
        File::ensureDirectoryExists($tmp, 0775, true);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'tempDir' => $tmp,
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
        ]);

        $html = '<h2>' . $this->e($title) . '</h2>';
        $html .= '<p><strong>Generated:</strong> ' . $this->e(now()->toIso8601String()) . '</p>';

        if ($summary) {
            $html .= '<table border="1" cellpadding="4" cellspacing="0" style="border-collapse:collapse;margin-bottom:12px;width:auto">';
            foreach ($summary as $key => $value) {
                $html .= '<tr><th align="left">' . $this->e((string) $key) . '</th><td>' . $this->e($this->cell($value)) . '</td></tr>';
            }
            $html .= '</table>';
        }

        foreach ($notes as $note) {
            $html .= '<p style="font-size:10px">' . $this->e($note) . '</p>';
        }

        $html .= '<table border="1" cellpadding="3" cellspacing="0" style="border-collapse:collapse;width:100%;font-size:9px">';
        $html .= '<thead><tr>';
        foreach ($columns as $column) {
            $html .= '<th align="left">' . $this->e((string) $column) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $column) {
                $html .= '<td>' . $this->e($this->cell($row[$column] ?? null)) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';

        $mpdf->WriteHTML($html);
        $path = $directory . DIRECTORY_SEPARATOR . $base . '.pdf';
        file_put_contents($path, $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN));

        return $path;
    }

    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }

        return (string) $value;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function safeName(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9_-]+/', '-', $value) ?: 'migration-report';

        return trim($value, '-');
    }

    private function sheetTitle(string $title): string
    {
        $title = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]+/', ' ', $title) ?: 'Report';

        return substr(trim($title), 0, 31) ?: 'Report';
    }
}

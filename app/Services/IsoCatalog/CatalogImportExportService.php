<?php

namespace App\Services\IsoCatalog;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;
use RuntimeException;

/** Bounded, permission-aware exchange boundary; storage is injected by the caller. */
class CatalogImportExportService
{
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 10485760;

    public function __construct(private readonly ValidationEngine $validationEngine) {}

    /**
     * Validate all rows first, then persist valid rows only when failures are <=10%.
     * $persist receives the validated row and the authenticated actor; it must apply tenant scope.
     *
     * @return array{imported:int,failed:int,rejected:bool,failure_report_csv:?string}
     */
    public function import(UploadedFile $file, $user, iterable $fields, string $moduleKey, callable $persist, ?int $recordId = null): array
    {
        Gate::forUser($user)->authorize('admin_iso_records_import');
        if ($file->getSize() > self::MAX_BYTES) throw ValidationException::withMessages(['file' => 'Import file exceeds the 10 MB limit.']);
        $rows = $this->readRows($file);
        if (count($rows) > self::MAX_ROWS) throw ValidationException::withMessages(['file' => 'Import file exceeds the 5,000 row limit.']);
        $fields = collect($fields)->keyBy('technical_key');
        $failures = []; $valid = [];
        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;
            if (!isset($row['technical_key']) || !isset($fields[$row['technical_key']])) {
                $failures[] = ['row' => $rowNumber, 'error' => 'Unknown or missing technical_key.']; continue;
            }
            $unknown = array_diff(array_keys($row), array_merge(['technical_key'], $fields->keys()->all()));
            if ($unknown) { $failures[] = ['row' => $rowNumber, 'error' => 'Unknown fields: ' . implode(', ', $unknown)]; continue; }
            $payload = $row;
            unset($payload['technical_key']);
            try {
                // M12.4 R5: system_only ignored; workflow_only rejected on import; ordinary accepted.
                $payload = app(WritePolicyEnforcer::class)->sanitize($payload);
                $validated = $this->validationEngine->validate($payload, $fields->values(), $moduleKey, $recordId);
                $valid[] = [$rowNumber, array_merge($row, $validated)];
            }
            catch (ValidationException $e) { $failures[] = ['row' => $rowNumber, 'error' => implode('; ', collect($e->errors())->flatten()->all())]; }
              catch (\DomainException $e) { $failures[] = ['row' => $rowNumber, 'error' => $e->getMessage()]; }
        }
        $rejected = count($rows) > 0 && (count($failures) / count($rows)) > 0.10;
        if ($rejected) return ['imported' => 0, 'failed' => count($failures), 'rejected' => true, 'failure_report_csv' => $this->failureCsv($failures)];
        DB::transaction(function () use ($valid, $persist, $user) {
            foreach ($valid as [$rowNumber, $row]) $persist($row, $user);
        });
        return ['imported' => count($valid), 'failed' => count($failures), 'rejected' => false, 'failure_report_csv' => $failures ? $this->failureCsv($failures) : null];
    }

    /** Export query must already be permission and organisation scoped by RecordPolicy. */
    public function export(Builder $query, iterable $fields, $user, string $format = 'csv'): Response
    {
        Gate::forUser($user)->authorize('admin_iso_records_export');
        $keys = collect($fields)->pluck('technical_key')->prepend('technical_key')->unique()->values()->all();
        $rows = $query->get()->map(function ($record) use ($keys) {
            $row = ['technical_key' => $record->technical_key ?? null];
            foreach (array_slice($keys, 1) as $key) $row[$key] = data_get($record, $key);
            return array_map(fn($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $v, $row);
        })->prepend($keys)->all();
        if ($format === 'xlsx') return Excel::download(new class($rows) implements FromArray {
            public function __construct(private array $rows) {} public function array(): array { return $this->rows; }
        }, 'iso-records.xlsx');
        if ($format !== 'csv') throw new RuntimeException('Export format must be csv or xlsx.');
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'wb'); fwrite($out, "\xEF\xBB\xBF"); foreach ($rows as $row) fputcsv($out, $row); fclose($out);
        }, 'iso-records.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Export only catalog tables and caller-selected, schema-verified columns. */
    public function exportCatalog(Builder $query, array $columns, $user, string $format = 'csv', string $filename = 'iso-catalog')
    {
        Gate::forUser($user)->authorize('admin_iso_catalog_import_export');
        $table = $query->getModel()->getTable();
        if (!str_starts_with($table, 'iso_catalog_')) throw new RuntimeException('Catalog export accepts catalog models only.');
        $available = \Illuminate\Support\Facades\Schema::getColumnListing($table);
        $columns = array_values(array_unique(array_intersect($columns, $available)));
        if (!$columns) throw new RuntimeException('No valid catalog columns were selected.');
        $rows = [$columns];
        foreach ($query->get($columns) as $item) {
            $rows[] = array_map(function ($column) use ($item) {
                $value = $item->getAttribute($column);
                return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : $value;
            }, $columns);
        }
        if ($format === 'xlsx') return Excel::download(new class($rows) implements FromArray {
            public function __construct(private array $rows) {} public function array(): array { return $this->rows; }
        }, $filename . '.xlsx');
        if ($format !== 'csv') throw new RuntimeException('Export format must be csv or xlsx.');
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'wb'); fwrite($out, "\xEF\xBB\xBF"); foreach ($rows as $row) fputcsv($out, $row); fclose($out);
        }, $filename . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Export a report payload that has already been built from a RecordPolicy-scoped query. */
    public function exportRows(array $columns, array $rows, $user, string $format, string $filename)
    {
        Gate::forUser($user)->authorize('admin_iso_records_export');
        $matrix = [array_values($columns)];
        foreach ($rows as $row) {
            $matrix[] = array_map(function ($key) use ($row) {
                $value = $row[$key] ?? null;
                return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $value;
            }, array_keys($columns));
        }
        if ($format === 'json') return response()->streamDownload(function () use ($columns, $rows) {
            echo json_encode(array_map(fn($row) => array_combine(array_keys($columns), array_map(fn($key) => $row[$key] ?? null, array_keys($columns))), $rows), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }, $filename . '.json', ['Content-Type' => 'application/json; charset=UTF-8']);
        if ($format === 'xlsx') return Excel::download(new class($matrix) implements FromArray {
            public function __construct(private array $rows) {}
            public function array(): array { return $this->rows; }
        }, $filename . '.xlsx');
        if ($format !== 'csv') throw new RuntimeException('Report export format must be csv, xlsx, or json.');
        return response()->streamDownload(function () use ($matrix) {
            $out = fopen('php://output', 'wb'); fwrite($out, "\xEF\xBB\xBF");
            foreach ($matrix as $row) fputcsv($out, $row);
            fclose($out);
        }, $filename . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function readRows(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if ($extension === 'csv') {
            $handle = fopen($file->getRealPath(), 'rb'); if (!$handle) throw new RuntimeException('Unable to read import file.');
            $header = fgetcsv($handle); if (!$header) return [];
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); $rows = [];
            while (($values = fgetcsv($handle)) !== false) {
                if (count($values) !== count($header)) { $rows[] = ['__malformed_row' => true]; continue; }
                $rows[] = array_combine($header, $values);
            }
            fclose($handle); return $rows;
        }
        if ($extension === 'xlsx') {
            $sheets = Excel::toArray(new class implements ToArray { public function array(array $array) {} }, $file);
            $sheet = $sheets[0] ?? []; if (!$sheet) return [];
            $header = array_map('strval', array_shift($sheet)); $rows = [];
            foreach ($sheet as $values) { if (count($values) !== count($header)) { $rows[] = ['__malformed_row' => true]; continue; } $rows[] = array_combine($header, $values); }
            return $rows;
        }
        throw ValidationException::withMessages(['file' => 'Only CSV and XLSX files are supported.']);
    }

    private function failureCsv(array $failures): string
    {
        $stream = fopen('php://temp', 'w+b'); fputcsv($stream, ['row_number', 'error']);
        foreach ($failures as $failure) fputcsv($stream, [$failure['row'], $failure['error']]);
        rewind($stream); $csv = stream_get_contents($stream); fclose($stream); return (string)$csv;
    }
}

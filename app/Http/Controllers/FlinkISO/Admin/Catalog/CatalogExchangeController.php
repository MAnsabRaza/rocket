<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\FlinkISO\Admin\Catalog\CatalogImportRequest;
use App\Repositories\FlinkISO\CatalogRepository;
use App\Services\IsoCatalog\CatalogImportExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Database\QueryException;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Facades\Excel;

class CatalogExchangeController extends Controller
{
    public function __construct(private CatalogRepository $catalog, private CatalogImportExportService $exchange) {}

    public function export(Request $request, string $entity)
    {
        $this->authorize('admin_iso_catalog_import_export');
        if (!in_array($entity, ['standards','editions','clauses','modules','field-groups','fields','lookups','lookup-values','validation-rules'], true)) abort(404);
        $query = $this->catalog->queryEntity($entity);
        $key = ['standards'=>'code','editions'=>'version_year','clauses'=>'clause_number','modules'=>'technical_key','field-groups'=>'technical_key','fields'=>'technical_key','lookups'=>'technical_key','lookup-values'=>'value_key','validation-rules'=>'rule_id'][$entity] ?? null;
        if (!$key) abort(404);
        $columns = array_values(array_diff(Schema::getColumnListing($query->getModel()->getTable()), ['id', 'created_at', 'updated_at']));
        array_unshift($columns, $key); $columns = array_values(array_unique($columns));
        return $this->exchange->exportCatalog($query, $columns, $request->user(), $request->query('format', 'csv'), 'iso-catalog-' . $entity);
    }

    /** Create-only CSV/XLSX import. Existing rows are never overwritten, preserving frozen translations. */
    public function import(CatalogImportRequest $request, string $entity)
    {
        $this->authorize('admin_iso_catalog_import_export');
        if (!in_array($entity, ['standards','editions','clauses','modules','field-groups','fields','lookups','lookup-values','validation-rules'], true)) abort(404);
        $query = $this->catalog->queryEntity($entity);
        $table = $query->getModel()->getTable();
        $file = $request->file('file');
        if ($file->getSize() > CatalogImportExportService::MAX_BYTES) return back()->withErrors(['file' => __('flinkiso_catalog.file_too_large')]);
        $rows = $this->readRows($file);
        if (count($rows) > CatalogImportExportService::MAX_ROWS) return back()->withErrors(['file' => __('flinkiso_catalog.too_many_rows')]);
        if (!$rows) return $this->failureReport([['row' => 1, 'error' => __('flinkiso_catalog.no_import_rows')]]);
        $allowed = array_diff(Schema::getColumnListing($table), ['id', 'created_at', 'updated_at']);
        $jsonColumns = match ($entity) {
            'modules' => ['name', 'description'], 'field-groups' => ['name'], 'clauses' => ['title'],
            'fields' => ['validation_parameters', 'locale_coverage'], 'lookups', 'lookup-values' => ['label_key'],
            'validation-rules' => ['parameters'], default => [],
        };
        // Empty export cells carry no type information: booleans are printed as
        // '' for false, JSON nulls as '', and nullable columns as ''. Normalise
        // them from the table's own column metadata so an unmodified export can
        // be re-imported without hand-editing cells.
        $columnMeta = collect(DB::select('SHOW COLUMNS FROM `' . $table . '`'))->keyBy('Field');
        $booleanColumns = $columnMeta->filter(fn ($column) => preg_match('/^tinyint\(1\)/i', (string) $column->Type) === 1)->keys()->all();
        $nullableColumns = $columnMeta->filter(fn ($column) => strtoupper((string) $column->Null) === 'YES')->keys()->all();
        $integerColumns = $columnMeta->filter(fn ($column) => preg_match('/^(?:tinyint|smallint|mediumint|int|bigint|decimal)\b/i', (string) $column->Type) === 1 && preg_match('/^tinyint\(1\)/i', (string) $column->Type) !== 1)->keys()->all();
        $errors = []; $prepared = []; $seen = [];
        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;
            $row = $this->normalizeImportRow($row, $jsonColumns, $booleanColumns, $nullableColumns, $integerColumns, $columnMeta, $errors, $rowNumber);
            if ($entity === 'fields' && isset($row['data_type']) && preg_match('/^relation:(users|departments|processes)$/', (string)$row['data_type'], $relationMatch)) {
                $row['relation_target'] = $row['relation_target'] ?? $relationMatch[1];
            }
            $unknown = array_diff(array_keys($row), $allowed);
            if ($unknown) { $errors[] = ['row' => $rowNumber, 'error' => __('flinkiso_catalog.unknown_columns', ['columns' => implode(', ', $unknown)])]; continue; }
            $rules = $this->importRules($entity, $row);
            $validator = Validator::make($row, $rules);
            if ($validator->fails()) { foreach ($validator->errors()->all() as $message) $errors[] = ['row' => $rowNumber, 'error' => $message]; continue; }
            $identity = match ($entity) {
                'standards' => (string)$row['code'], 'editions' => $row['standard_id'].':'.$row['version_year'],
                'clauses' => $row['edition_id'].':'.$row['clause_number'], 'lookup-values' => $row['lookup_id'].':'.$row['value_key'],
                default => (string)($row['technical_key'] ?? $row['rule_id'] ?? ''),
            };
            if (isset($seen[$identity])) { $errors[] = ['row' => $rowNumber, 'error' => __('flinkiso_catalog.duplicate_import_identity')]; continue; }
            $seen[$identity] = true;
            $prepared[] = $row;
        }
        // Imports are atomic: any bad row rejects the file and produces a downloadable row report.
        if ($errors) return $this->failureReport($errors);
        try {
            DB::transaction(function () use ($entity, $prepared) { foreach ($prepared as $row) $this->catalog->createEntity($entity, $row); });
        } catch (QueryException $exception) {
            report($exception);
            return $this->failureReport([['row' => 0, 'error' => __('flinkiso_catalog.import_conflict')]]);
        }
        return $request->expectsJson() ? response()->json(['imported' => count($prepared)]) : back()->with('success', __('flinkiso_catalog.imported', ['count' => count($prepared)]));
    }

    private function importRules(string $entity, array $row): array
    {
        return match ($entity) {
            'standards' => ['code' => ['required', 'string', 'max:32', 'unique:iso_catalog_standards,code'], 'title' => ['required', 'string', 'max:190'], 'is_active' => ['sometimes', 'boolean']],
            'editions' => ['standard_id' => ['required', 'exists:iso_catalog_standards,id'], 'version_year' => ['required', 'integer', 'between:1900,2200', 'unique:iso_catalog_editions,version_year,NULL,id,standard_id,' . (int)($row['standard_id'] ?? 0)], 'status' => ['sometimes', 'in:active,inactive,proposed,retired']],
            'clauses' => ['edition_id' => ['required', 'exists:iso_catalog_editions,id'], 'clause_number' => ['required', 'string', 'max:32', 'unique:iso_catalog_clauses,clause_number,NULL,id,edition_id,' . (int)($row['edition_id'] ?? 0)], 'title' => ['nullable', 'array'], 'structure_verified_status' => ['sometimes', 'in:unverified,verified,not_applicable']],
            'modules' => ['technical_key' => ['required', 'string', 'max:100', 'unique:iso_catalog_modules,technical_key'], 'name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:190']],
            'field-groups' => ['technical_key' => ['required', 'string', 'max:100', 'unique:iso_catalog_field_groups,technical_key'], 'name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:190'], 'module_id' => ['nullable', 'exists:iso_catalog_modules,id']],
            'fields' => ['technical_key' => ['required', 'string', 'max:120', 'unique:iso_catalog_fields,technical_key'], 'label_key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]*$/'], 'data_type' => ['required', 'regex:/^(string(:20|:50|:100|:255)?|text|integer|decimal|date|datetime|boolean|enum|relation(:users|:departments|:processes)?|attachment|json)$/'], 'required_rule' => ['required', 'in:always,conditional,optional'], 'required_condition' => ['nullable', 'regex:/^(status_in|module_in|[a-z][a-z0-9_]*_in|required_unless_set|set_together)\([A-Za-z0-9_., -]+\)$/'], 'validation_parameters' => ['nullable', 'array'], 'relation_target' => ['nullable', 'in:users,departments,processes'], 'lookup_key' => ['nullable', 'exists:iso_catalog_lookups,technical_key'], 'standard_code' => ['nullable', 'exists:iso_catalog_standards,code'], 'field_group_id' => ['nullable', 'exists:iso_catalog_field_groups,id'], 'status' => ['sometimes', 'in:proposed,active,inactive,retired']],
            'lookups' => ['technical_key' => ['required', 'string', 'max:100', 'unique:iso_catalog_lookups,technical_key'], 'label_key' => ['required', 'array'], 'label_key.en' => ['required', 'string']],
            'lookup-values' => ['lookup_id' => ['required', 'exists:iso_catalog_lookups,id'], 'value_key' => ['required', 'string', 'max:100', 'unique:iso_catalog_lookup_values,value_key,NULL,id,lookup_id,' . (int)($row['lookup_id'] ?? 0)], 'label_key' => ['required', 'array'], 'label_key.en' => ['required', 'string']],
            'validation-rules' => ['rule_id' => ['required', 'string', 'max:32', 'unique:iso_catalog_validation_rules,rule_id'], 'rule_type' => ['required', 'string', 'max:64'], 'parameters' => ['nullable', 'array']],
            default => throw new \InvalidArgumentException('Unsupported catalog entity for import.'),
        };
    }

    /**
     * Turn exported empty cells into valid database values.
     *
     * The CSV/XLSX exporters render an empty cell for a NULL value and for a
     * false boolean, and XLSX additionally yields a real null for an empty
     * cell. Without this step a direct re-import fails: rtl_rendering (NOT
     * NULL) receives NULL, and an empty JSON column fails json_decode.
     *
     * @param array<int, string> $jsonColumns
     * @param array<int, string> $booleanColumns
     * @param array<int, string> $nullableColumns
     * @param array<int, string> $integerColumns
     * @param \Illuminate\Support\Collection<string, object> $columnMeta
     * @param array<int, array{row:int, error:string}> $errors
     */
    private function normalizeImportRow(
        array $row,
        array $jsonColumns,
        array $booleanColumns,
        array $nullableColumns,
        array $integerColumns,
        $columnMeta,
        array &$errors,
        int $rowNumber
    ): array {
        foreach ($jsonColumns as $column) {
            if (!array_key_exists($column, $row)) continue;
            $value = $row[$column];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $row[$column] = null;
                continue;
            }
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $errors[] = ['row' => $rowNumber, 'error' => __('flinkiso_catalog.invalid_json_column', ['column' => $column])];
                    continue;
                }
                $row[$column] = $decoded;
            }
        }

        foreach ($booleanColumns as $column) {
            if (!array_key_exists($column, $row)) continue;
            $value = $row[$column];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                // The exporter prints boolean false as an empty cell.
                $row[$column] = false;
                continue;
            }
            if (is_string($value)) {
                $normalized = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($normalized !== null) $row[$column] = $normalized;
            }
        }

        foreach ($nullableColumns as $column) {
            if (in_array($column, $jsonColumns, true) || in_array($column, $booleanColumns, true)) continue;
            if (array_key_exists($column, $row) && $row[$column] === '') $row[$column] = null;
        }

        foreach ($integerColumns as $column) {
            if (!array_key_exists($column, $row)) continue;
            $value = $row[$column];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $default = $columnMeta->get($column)?->Default;
                $row[$column] = $default !== null ? (int) $default : null;
            }
        }

        return $row;
    }

    private function readRows($file): array
    {
        if (strtolower($file->getClientOriginalExtension()) === 'xlsx') {
            $sheets = Excel::toArray(new class implements ToArray { public function array(array $array) {} }, $file);
            $sheet = $sheets[0] ?? []; if (!$sheet) return [];
            $header = array_map('strval', array_shift($sheet));
            return array_values(array_map(fn($values) => count($values) === count($header) ? array_combine($header, $values) : ['__invalid_row' => true], array_filter($sheet, fn($values) => $values !== [null])));
        }
        $handle = fopen($file->getRealPath(), 'rb');
        if (!$handle) throw new \RuntimeException('Unable to read catalog import file.');
        $header = fgetcsv($handle); if (!$header) { fclose($handle); return []; }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) === count($header)) $rows[] = array_combine($header, $values);
            else $rows[] = ['__invalid_row' => true];
        }
        fclose($handle); return $rows;
    }

    private function failureReport(array $errors)
    {
        $stream = fopen('php://temp', 'w+b'); fputcsv($stream, ['row_number', 'error']);
        foreach ($errors as $error) fputcsv($stream, [$error['row'], $error['error']]);
        rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
        return response($csv, 422, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="catalog-import-failures.csv"']);
    }
}

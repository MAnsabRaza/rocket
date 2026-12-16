<?php

namespace App\Services\IsoCatalog\Reports;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogModule;
use App\Services\FlinkISO\ReferenceData\ReferenceTableResolver;
use App\Services\IsoCatalog\RecordScopeService;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * M12.6 shared report logic: permission-aware scope, exact columns, filters,
 * cross-module union, heat map, CSV/XLSX/PDF output.
 */
abstract class AbstractReportService
{
    protected string $reportId = '';

    public function __construct(
        protected readonly RecordScopeService $scopeService,
        protected readonly PdfReportRenderer $pdfRenderer,
    ) {}

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $definition = ReportRegistry::REPORTS[$this->reportId] ?? null;
        if ($definition === null) throw new \DomainException("Unknown M12.6 report {$this->reportId}.");
        return $definition;
    }

    public function id(): string { return $this->reportId; }

    /** @return array<int, string> */
    public function getColumns(): array { return $this->definition()['columns']; }

    public function getTitle(): string { return $this->translate($this->definition()['title'], $this->definition()['fallback_title']); }

    public function getPdfTemplateId(): string { return $this->definition()['pdf']; }

    /** @return array<string, mixed> */
    public function build(User $user, array $filters = []): array
    {
        $rows = $this->rows($user, $filters);
        $payload = [
            'report_id' => $this->reportId,
            'title' => $this->getTitle(),
            'title_key' => $this->definition()['title'],
            'pdf_template' => $this->getPdfTemplateId(),
            'columns' => $this->getColumns(),
            'column_labels' => $this->columnLabels(),
            'rows' => $rows,
            'record_count' => count($rows),
            'filters' => $this->normalizeFilters($filters),
            'generated_at' => now()->toIso8601String(),
            'locale' => app()->getLocale(),
            'direction' => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',
            'pdf_header' => $this->translate($this->definition()['pdf_header'], $this->definition()['fallback_title']),
        ] + $this->contextMeta();
        if (!empty($this->definition()['heat_map'])) $payload['heat_map'] = $this->heatMap($rows);
        return $payload;
    }

    /** @return array<int, array<string, mixed>> */
    public function rows(User $user, array $filters = []): array
    {
        $this->assertExportPermission($user);
        $filters = $this->normalizeFilters($filters);
        $modules = IsoCatalogModule::whereIn('technical_key', $this->definition()['modules'])->pluck('id')->all();
        $query = Record::query()->whereIn('module_id', $modules)->with(['module', 'standard', 'edition']);
        $query = $this->scopeService->applyScope($query, $user);
        $query = $this->applySqlFilters($query, $filters);
        $rows = [];
        // Sort in PHP: ordering wide JSON rows in MySQL can exceed sort_buffer_size.
        foreach ($query->get()->sortBy('technical_key') as $record) {
            $row = [];
            foreach ($this->getColumns() as $column) $row[$column] = $this->value($record, $column);
            if (!$this->rowMatches($record, $row, $filters)) continue;
            $rows[] = $row;
        }
        return $rows;
    }

    public function generateCsv(User $user, array $filters = []): string
    {
        $payload = $this->build($user, $filters);
        $path = $this->outputPath('csv');
        $stream = fopen($path, 'w+b'); fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $payload['columns']);
        foreach ($payload['rows'] as $row) { $line = []; foreach ($payload['columns'] as $column) $line[] = $this->cell($row[$column] ?? null); fputcsv($stream, $line); }
        fclose($stream);
        return $path;
    }

    public function generateXlsx(User $user, array $filters = []): string
    {
        $payload = $this->build($user, $filters);
        $spreadsheet = new Spreadsheet(); $sheet = $spreadsheet->getActiveSheet(); $sheet->setTitle(substr($this->reportId, 0, 31));
        $sheet->fromArray($payload['columns'], null, 'A1');
        $r = 2;
        foreach ($payload['rows'] as $row) { $line = []; foreach ($payload['columns'] as $column) $line[] = $this->cell($row[$column] ?? null); $sheet->fromArray($line, null, 'A' . $r); $r++; }
        $path = $this->outputPath('xlsx'); (new XlsxWriter($spreadsheet))->save($path); return $path;
    }

    public function generatePdf(User $user, array $filters = []): string
    {
        $payload = $this->build($user, $filters);
        return $this->pdfRenderer->render($payload, $user);
    }

    /** @return array<int, string> */
    public function availableFilters(): array { return $this->definition()['filters']; }

    /** @return array<string, string> */
    public function columnLabels(): array
    {
        $labels = [];
        foreach ($this->getColumns() as $column) $labels[$column] = $this->translate('flinkiso.fields.' . $column, ucwords(str_replace('_', ' ', $column)));
        return $labels;
    }

    /** @return array<string, int> */
    public function heatMap(array $rows): array
    {
        $bands = ['low' => 0, 'medium' => 0, 'high' => 0, 'critical' => 0];
        foreach ($rows as $row) {
            $level = strtolower((string) ($row['common_risk_level'] ?? ''));
            if (isset($bands[$level])) $bands[$level]++;
            elseif ($level === '') $bands['low'] += 0;
        }
        return $bands;
    }

    /** Cross-module union uses both modules with shared filters; columns stay exact. */
    public function isUnion(): bool { return !empty($this->definition()['union']); }

    /** Resolve qms_doc_related_process -> processes. No column is emitted (R3 exact columns). */
    public function documentProcess(Record $record): ?string
    {
        $reference = data_get($record->record_data, 'qms_doc_related_process');
        if ($reference === null || $reference === '') return null;
        $resolver = app(ReferenceTableResolver::class);
        $schema = $resolver->schema('processes');
        if (!$schema->hasTable('processes')) return (string) $reference;
        $nameColumn = $schema->hasColumn('processes', 'name') ? 'name' : 'id';
        $query = $resolver->table('processes')->where('id', $reference);
        if ($schema->hasColumn('processes', 'deleted_at')) $query->whereNull('deleted_at');
        return (string) ($query->value($nameColumn) ?? $reference);
    }

    protected function value(Record $record, string $column): mixed
    {
        if ($column === 'common_status') return $record->status;
        if ($column === 'common_version') return $record->common_version ?? $record->version;
        $data = (array) ($record->record_data ?? []);
        if (array_key_exists($column, $data)) return $data[$column];
        return $record->getAttribute($column);
    }

    protected function rowMatches(Record $record, array $row, array $filters): bool
    {
        $map = $this->definition()['filter_map'] ?? [];
        foreach ($map as $filter => $target) {
            if (!array_key_exists($filter, $filters) || $filters[$filter] === null || $filters[$filter] === '') continue;
            $expected = $filters[$filter];
            if (str_starts_with($target, 'date_range:')) {
                $column = substr($target, 11);
                $from = $filters['date_from'] ?? $filters[$filter . '_from'] ?? null;
                $to = $filters['date_to'] ?? $filters[$filter . '_to'] ?? null;
                $value = $row[$column] ?? null;
                if (($from || $to) && !$value) return false;
                if ($value) {
                    try { $date = Carbon::parse((string) $value)->toDateString(); } catch (\Throwable) { return false; }
                    if ($from && $date < Carbon::parse((string) $from)->toDateString()) return false;
                    if ($to && $date > Carbon::parse((string) $to)->toDateString()) return false;
                }
                continue;
            }
            if (str_starts_with($target, 'expiring:')) {
                $column = substr($target, 9); $days = (int) $expected; $value = $row[$column] ?? null;
                if (!$value) return false;
                $date = Carbon::parse((string) $value)->toDateString(); $today = now()->toDateString(); $limit = now()->addDays($days)->toDateString();
                if ($date < $today || $date > $limit) return false;
                continue;
            }
            if (str_starts_with($target, 'due:')) {
                $column = substr($target, 4); $value = $row[$column] ?? null;
                if (!$value || Carbon::parse((string) $value)->toDateString() > now()->toDateString()) return false;
                continue;
            }
            if (str_starts_with($target, 'overdue:')) {
                $column = substr($target, 8); $value = $row[$column] ?? null; $status = (string) ($row['common_status'] ?? '');
                if (!$value || Carbon::parse((string) $value)->toDateString() >= now()->toDateString() || in_array($status, ['published', 'archived'], true)) return false;
                continue;
            }
            if (str_starts_with($target, 'truthy:')) {
                $column = substr($target, 7); if (!$this->truthy($row[$column] ?? null)) return false;
                continue;
            }
            $actual = $this->filterValue($record, $row, $target);
            if ((string) $actual !== (string) $expected) return false;
        }
        return true;
    }

    /** Filter targets may be report columns or record attributes not printed as columns. */
    protected function filterValue(Record $record, array $row, string $target): mixed
    {
        if (array_key_exists($target, $row)) return $row[$target];
        if ($target === 'common_status') return $record->status;
        $data = (array) ($record->record_data ?? []);
        if (array_key_exists($target, $data)) return $data[$target];
        return $record->getAttribute($target);
    }

    protected function applySqlFilters(Builder $query, array $filters): Builder
    {
        foreach (['department' => 'common_department', 'process' => 'common_process', 'status' => 'status'] as $input => $column) {
            if (isset($filters[$input]) && $filters[$input] !== '') $query->where($column, $filters[$input]);
        }
        return $query;
    }

    protected function normalizeFilters(array $filters): array
    {
        $allowed = array_merge($this->availableFilters(), ['date_from', 'date_to']);
        $normalized = [];
        foreach ($filters as $key => $value) if (in_array($key, $allowed, true) && $value !== null && $value !== '') $normalized[$key] = $value;
        return $normalized;
    }

    /** Header context: standard(s), edition, catalog release label. */
    protected function contextMeta(): array
    {
        // Aggregate first: ORDER BY over the large immutable snapshot can exceed sort_buffer_size.
        $versionNo = (int) DB::table('iso_catalog_versions')->where('status', 'published')->max('version_no');
        $release = $versionNo > 0
            ? (string) DB::table('iso_catalog_versions')->where('version_no', $versionNo)->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.release_version')) AS release_version")->value('release_version')
            : '1.0.0';
        if ($release === '') $release = (string) $versionNo;
        return [
            'standard' => \App\Models\IsoCatalogStandard::where('is_active', true)->orderBy('code')->pluck('title')->implode(', '),
            'edition' => '2026',
            'catalog_version' => $release,
        ];
    }

    protected function assertExportPermission(User $user): void
    {
        if (!Gate::forUser($user)->allows('admin_iso_records_export')) throw new \DomainException('admin_iso_records_export required.');
    }

    protected function translate(string $key, string $fallback): string
    {
        $value = __($key);
        if ($value === $key || trim((string) $value) === '') $value = __($key, [], 'en');
        if ($value === $key || trim((string) $value) === '') return $fallback;
        return (string) $value;
    }

    protected function truthy($value): bool { return !in_array($value, [null, '', '0', 0, false, 'false', 'no'], true); }

    protected function cell($value): string
    {
        if ($value === null) return '';
        if (is_array($value)) return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($value instanceof \DateTimeInterface) return $value->format('Y-m-d');
        return (string) $value;
    }

    protected function outputPath(string $extension): string
    {
        $dir = storage_path('app/reports/' . $extension);
        if (!is_dir($dir)) File::makeDirectory($dir, 0755, true, true);
        return $dir . DIRECTORY_SEPARATOR . $this->reportId . '-' . Str::uuid() . '.' . $extension;
    }
}

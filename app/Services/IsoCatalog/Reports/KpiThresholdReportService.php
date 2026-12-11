<?php

namespace App\Services\IsoCatalog\Reports;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogModule;
use App\Models\IsoContentKpi;
use App\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * M14.2 RPT-KPI-01 — KPI and Threshold Report.
 *
 * Exact columns (R3):
 * kpi_name, kpi_purpose, formula, unit, frequency, target_value, actual_value,
 * variance, threshold_status, responsible_role, last_measured.
 *
 * KPI definitions come from the M9 content pack (`iso_content_kpis`). Actual
 * values come from `iso_records.record_data` for the performance_evaluation
 * module (perf_metric_name / perf_metric_value / perf_target_value /
 * perf_measurement_date). Those record queries are permission-scoped.
 *
 * Note: there is no `perf_metric_value` SQL table in the frozen M11/M12 schema;
 * perf_metric_value is a module field stored in the record JSON. This is
 * documented in the M14.2 edge-case list.
 */
class KpiThresholdReportService extends AdditionalReportService
{
    protected string $reportId = 'RPT-KPI-01';

    private const DEFAULT_THRESHOLD_PERCENT = 10.0;
    private const PERFORMANCE_MODULE = 'performance_evaluation';

    /** @return array<int, string> */
    public function getColumns(): array
    {
        return AdditionalReportRegistry::REPORTS[$this->reportId]['columns'];
    }

    public function applyFilters(Builder $query, array $filters): Builder
    {
        // Only exact DB-backed filters belong here. `kpi_name` and
        // `threshold_status` are resolved in rows(): the name may be a localized
        // label, and the status is computed from the actual measurement.
        if (!empty($filters['frequency'])) {
            $query->where('frequency', $filters['frequency']);
        }

        return $query;
    }

    /** @return array<int, array<string, mixed>> */
    public function rows(User $user, array $filters = []): array
    {
        $this->assertExportPermission($user);
        $filters = $this->normalizeFilters($filters);

        $performance = $this->performanceIndex($user);

        $query = IsoContentKpi::query()->where('is_active', true);
        $query = $this->applyFilters($query, $filters);

        $rows = [];
        foreach ($query->orderBy('technical_key')->get() as $kpi) {
            $row = $this->kpiRow($kpi, $this->matchPerformance($kpi, $performance));

            if (!empty($filters['kpi_name']) && !$this->matchesName($row['kpi_name'], $kpi->technical_key, $filters['kpi_name'])) {
                continue;
            }
            if (!empty($filters['threshold_status']) && $row['threshold_status'] !== $filters['threshold_status']) {
                continue;
            }
            if (!empty($filters['frequency']) && $row['frequency'] !== $filters['frequency']) {
                continue;
            }
            if (!empty($filters['responsible_role']) && !$this->matchesRole($row['responsible_role'], $filters['responsible_role'])) {
                continue;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    public function calculateVariance(float $target, float $actual): float
    {
        if ($target == 0.0) {
            return 0.0;
        }

        return round((($actual - $target) / $target) * 100, 2);
    }

    public function determineThresholdStatus(float $variance, float $threshold): string
    {
        $threshold = $threshold > 0 ? $threshold : self::DEFAULT_THRESHOLD_PERCENT;
        $deviation = abs($variance);

        if ($deviation < $threshold) {
            return 'on_track';
        }
        if ($deviation <= $threshold * 2) {
            return 'at_risk';
        }

        return 'breached';
    }

    /** @return array<string, Record> */
    private function performanceIndex(User $user): array
    {
        $moduleIds = IsoCatalogModule::where('technical_key', self::PERFORMANCE_MODULE)->pluck('id')->all();
        if ($moduleIds === []) {
            return [];
        }

        $query = Record::query()->whereIn('module_id', $moduleIds);
        $query = $this->scopeService->applyScope($query, $user);

        $index = [];
        foreach ($query->get() as $record) {
            $name = (string) ($record->record_data['perf_metric_name'] ?? '');
            $key = $this->normalize($name);
            if ($key === '') {
                continue;
            }
            if (!isset($index[$key]) || $this->isLater($record, $index[$key])) {
                $index[$key] = $record;
            }
        }

        return $index;
    }

    /** @param array<string, Record> $index */
    private function matchPerformance(IsoContentKpi $kpi, array $index): ?Record
    {
        $aliases = [
            $this->normalize((string) $kpi->technical_key),
            $this->normalize('kpi_' . (string) $kpi->technical_key),
            $this->normalize($this->localized($kpi->name)),
            $this->normalize('kpi_' . $this->localized($kpi->name)),
        ];

        foreach ($aliases as $alias) {
            if ($alias !== '' && isset($index[$alias])) {
                return $index[$alias];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function kpiRow(IsoContentKpi $kpi, ?Record $record): array
    {
        $thresholds = (array) ($kpi->thresholds ?? []);
        $data = (array) ($record?->record_data ?? []);

        $target = $this->number($data['perf_target_value'] ?? $thresholds['target'] ?? null);
        $actual = $this->number($data['perf_metric_value'] ?? null);
        $variance = $target !== null && $actual !== null ? $this->calculateVariance($target, $actual) : null;
        $direction = (string) ($thresholds['direction'] ?? 'higher_is_better');

        return [
            'kpi_name' => $this->localized($kpi->name),
            'kpi_purpose' => $this->localized($kpi->description),
            'formula' => (string) ($kpi->formula ?? ''),
            'unit' => (string) ($kpi->unit ?? ($data['perf_metric_unit'] ?? '')),
            'frequency' => (string) ($kpi->frequency ?? ''),
            'target_value' => $target,
            'actual_value' => $actual,
            'variance' => $variance,
            'threshold_status' => $variance === null ? 'no_data' : $this->statusFor($variance, $direction),
            'responsible_role' => $this->roles($kpi->roles),
            'last_measured' => $data['perf_measurement_date'] ?? optional($record?->updated_at)->toDateTimeString(),
        ];
    }

    private function statusFor(float $variance, string $direction): string
    {
        // Convert the signed variance into the adverse deviation from target.
        $adverse = $direction === 'lower_is_better' ? max(0.0, $variance) : max(0.0, -$variance);

        return $this->determineThresholdStatus($adverse, self::DEFAULT_THRESHOLD_PERCENT);
    }

    private function localized(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }

        $locale = app()->getLocale();
        foreach ([$locale, 'en'] as $candidate) {
            if (isset($value[$candidate]) && trim((string) $value[$candidate]) !== '') {
                return (string) $value[$candidate];
            }
        }

        foreach ($value as $translation) {
            if (is_string($translation) && trim($translation) !== '') {
                return $translation;
            }
        }

        return '';
    }

    private function roles(mixed $roles): string
    {
        if (is_string($roles)) {
            return $roles;
        }
        if (!is_array($roles)) {
            return '';
        }
        if (isset($roles['owner']) && is_string($roles['owner'])) {
            return $roles['owner'];
        }

        return implode(', ', array_values(array_filter($roles, 'is_string')));
    }

    private function matchesName(string $name, mixed $technicalKey, string $filter): bool
    {
        $needle = $this->normalize($filter);
        if ($needle === '') {
            return true;
        }

        return str_contains($this->normalize($name), $needle)
            || str_contains($this->normalize((string) $technicalKey), $needle);
    }

    private function matchesRole(string $role, string $filter): bool
    {
        $needle = $this->normalize($filter);

        return $needle !== '' && str_contains($this->normalize($role), $needle);
    }

    private function normalize(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($value)), '_');
    }

    private function number(mixed $value): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    private function isLater(Record $candidate, Record $current): bool
    {
        $candidateDate = (string) ($candidate->record_data['perf_measurement_date'] ?? '');
        $currentDate = (string) ($current->record_data['perf_measurement_date'] ?? '');
        if ($candidateDate !== $currentDate) {
            return $candidateDate > $currentDate;
        }

        return (int) $candidate->id > (int) $current->id;
    }
}

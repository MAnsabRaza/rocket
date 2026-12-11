<?php

namespace App\Services\IsoCatalog\Reports;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * M14.2 RPT-COMPLETENESS-01 — Field Completeness Report.
 *
 * Exact columns (R3):
 * module, record_id, common_status, total_fields, filled_fields,
 * missing_fields, completeness_percentage, last_updated.
 *
 * For each scoped record it counts the active catalog fields of the record's
 * module (module_key = module technical key OR 'ALL' for the 15 common
 * fields), counts the non-empty values in record_data, and reports the
 * percentage. Read-only: SELECT queries only.
 */
class FieldCompletenessReportService extends AdditionalReportService
{
    protected string $reportId = 'RPT-COMPLETENESS-01';

    /** @var array<string, array<int, string>> */
    private array $fieldKeysByModule = [];

    /** @return array<int, string> */
    public function getColumns(): array
    {
        return AdditionalReportRegistry::REPORTS[$this->reportId]['columns'];
    }

    public function applyFilters(Builder $query, array $filters): Builder
    {
        if (!empty($filters['module'])) {
            $moduleIds = IsoCatalogModule::where('technical_key', $filters['module'])->pluck('id')->all();
            $moduleIds === []
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('module_id', $moduleIds);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query;
    }

    /** @return array<int, array<string, mixed>> */
    public function rows(User $user, array $filters = []): array
    {
        $this->assertExportPermission($user);
        $filters = $this->normalizeFilters($filters);

        $query = Record::query()->with('module');
        $query = $this->scopeService->applyScope($query, $user);
        $query = $this->applyFilters($query, $filters);

        $threshold = isset($filters['completeness_threshold']) && $filters['completeness_threshold'] !== ''
            ? (float) $filters['completeness_threshold']
            : null;

        $rows = [];
        foreach ($query->orderBy('id')->get() as $record) {
            $row = $this->calculateCompleteness($record);
            if ($threshold !== null && $row['completeness_percentage'] >= $threshold) {
                continue;
            }
            $rows[] = $row;
        }

        usort($rows, fn (array $a, array $b) => [$a['module'], $a['record_id']] <=> [$b['module'], $b['record_id']]);

        return $rows;
    }

    /**
     * Calculate the completeness of one record.
     *
     * @return array<string, mixed>
     */
    public function calculateCompleteness(Record $record): array
    {
        $moduleKey = (string) ($record->module->technical_key ?? '');
        $fieldKeys = $this->fieldKeys($moduleKey);
        $data = (array) ($record->record_data ?? []);

        $filled = 0;
        foreach ($fieldKeys as $fieldKey) {
            if ($this->isFilled($data[$fieldKey] ?? null)) {
                $filled++;
            }
        }

        $total = count($fieldKeys);
        $percentage = $total > 0 ? round(($filled / $total) * 100, 2) : 0.0;

        return [
            'module' => $moduleKey !== '' ? $moduleKey : 'unknown',
            'record_id' => $record->id,
            'common_status' => $record->status,
            'total_fields' => $total,
            'filled_fields' => $filled,
            'missing_fields' => max(0, $total - $filled),
            'completeness_percentage' => $percentage,
            'last_updated' => optional($record->updated_at)->toDateTimeString(),
        ];
    }

    /** @return array<int, string> */
    private function fieldKeys(string $moduleKey): array
    {
        $cacheKey = $moduleKey !== '' ? $moduleKey : '__none__';
        if (array_key_exists($cacheKey, $this->fieldKeysByModule)) {
            return $this->fieldKeysByModule[$cacheKey];
        }

        $query = IsoCatalogField::query()
            ->where('status', '!=', 'retired')
            ->where(function (Builder $scope) use ($moduleKey) {
                if ($moduleKey !== '' && $moduleKey !== 'ALL') {
                    $scope->where('module_key', $moduleKey)->orWhere('module_key', 'ALL');
                } else {
                    $scope->where('module_key', 'ALL');
                }
            })
            ->orderBy('display_order');

        return $this->fieldKeysByModule[$cacheKey] = $query->pluck('technical_key')->all();
    }

    private function isFilled(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            return trim($value) !== '';
        }
        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }
}

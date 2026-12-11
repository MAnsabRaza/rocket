<?php

namespace App\Services\IsoCatalog\Reports;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogModule;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * M14.2 RPT-RISK-SUMMARY-01 — Risk Summary Report.
 *
 * Exact columns (R3):
 * module, total_risks, low_count, medium_count, high_count, critical_count,
 * average_risk_score, top_risk_owner, top_risk_description, trend.
 *
 * Aggregates the `plan_risk_register` JSON field from the planning module.
 * All record queries are permission-scoped through RecordScopeService.
 * The trend compares the current 30-day window with the previous 30-day
 * window using the same scoped records.
 */
class RiskSummaryReportService extends AdditionalReportService
{
    protected string $reportId = 'RPT-RISK-SUMMARY-01';

    /** @var array<int, Record> */
    private array $scopedRecords = [];

    private ?User $currentUser = null;

    /** @var array<string, mixed> */
    private array $activeFilters = [];

    private Carbon $anchor;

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

        if (!empty($filters['department'])) {
            $query->where('common_department', (string) $filters['department']);
        }

        if (!empty($filters['process'])) {
            $query->where('common_process', (string) $filters['process']);
        }

        if (!empty($filters['date_from'])) {
            $query->whereDate('common_created_date', '>=', Carbon::parse((string) $filters['date_from'])->toDateString());
        }

        if (!empty($filters['date_to'])) {
            $query->whereDate('common_created_date', '<=', Carbon::parse((string) $filters['date_to'])->toDateString());
        }

        return $query;
    }

    /** @return array<string, mixed> */
    public function build(User $user, array $filters = []): array
    {
        $payload = parent::build($user, $filters);

        $labels = [];
        foreach (['low', 'medium', 'high', 'critical'] as $band) {
            $labels[$band] = $this->translate(
                'flinkiso.reports.rpt_risk_summary_01.levels.' . $band,
                ucfirst($band)
            );
        }
        $payload['level_labels'] = $labels;

        return $payload;
    }

    /** @return array<int, array<string, mixed>> */
    public function rows(User $user, array $filters = []): array
    {
        $this->assertExportPermission($user);
        $this->currentUser = $user;
        $filters = $this->normalizeFilters($filters);
        $this->activeFilters = $filters;

        $moduleKeys = !empty($filters['module'])
            ? [(string) $filters['module']]
            : (array) $this->definition()['modules'];
        $moduleIds = IsoCatalogModule::whereIn('technical_key', $moduleKeys)->pluck('id', 'technical_key')->all();
        if ($moduleIds === []) {
            $this->scopedRecords = [];

            return [];
        }

        $this->anchor = (!empty($filters['date_to']) ? Carbon::parse((string) $filters['date_to']) : now())->endOfDay();

        $query = Record::query()->whereIn('module_id', array_values($moduleIds))->with('module');
        $query = $this->scopeService->applyScope($query, $user);
        $query = $this->applyFilters($query, $filters);
        $this->scopedRecords = $query->orderBy('id')->get()->all();

        $rows = [];
        foreach ($moduleIds as $moduleKey => $moduleId) {
            $summary = $this->calculateRiskSummary((string) $moduleKey);
            if ($summary['total_risks'] === 0 && !$this->hasRecordsFor((string) $moduleKey)) {
                continue;
            }
            $summary['trend'] = $this->determineTrend((string) $moduleKey, $this->anchor);
            $rows[] = $summary;
        }

        return $rows;
    }

    /** @param array<int, array<string, mixed>> $rows @return array<string, int> */
    public function heatMap(array $rows): array
    {
        $bands = ['low' => 0, 'medium' => 0, 'high' => 0, 'critical' => 0];
        foreach ($rows as $row) {
            foreach (array_keys($bands) as $band) {
                $bands[$band] += (int) ($row[$band . '_count'] ?? 0);
            }
        }

        return $bands;
    }

    /**
     * Aggregate the risk register for one module from the scoped records.
     *
     * @return array<string, mixed>
     */
    public function calculateRiskSummary(string $module): array
    {
        $counts = ['low' => 0, 'medium' => 0, 'high' => 0, 'critical' => 0];
        $scores = [];
        $top = null;
        $topScore = null;

        foreach ($this->scopedRecords as $record) {
            if ((string) ($record->module->technical_key ?? '') !== $module) {
                continue;
            }

            $register = $this->register($record);
            foreach ($register as $risk) {
                if (!is_array($risk)) {
                    continue;
                }

                $score = $this->score($risk);
                $level = $this->level($risk, $score);

                if (!empty($this->activeFilters['risk_level']) && $level !== strtolower((string) $this->activeFilters['risk_level'])) {
                    continue;
                }

                $counts[$level]++;
                if ($score !== null) {
                    $scores[] = $score;
                }

                if ($topScore === null || ($score !== null && $score > $topScore)) {
                    $topScore = $score;
                    $top = [
                        'owner' => (string) ($risk['owner'] ?? $record->common_responsible_person ?? ''),
                        'description' => (string) ($risk['description'] ?? $risk['risk_description'] ?? $risk['risk_id'] ?? ''),
                    ];
                }
            }
        }

        $total = array_sum($counts);

        return [
            'module' => $module,
            'total_risks' => $total,
            'low_count' => $counts['low'],
            'medium_count' => $counts['medium'],
            'high_count' => $counts['high'],
            'critical_count' => $counts['critical'],
            'average_risk_score' => $scores === [] ? 0.0 : round(array_sum($scores) / count($scores), 2),
            'top_risk_owner' => $top['owner'] ?? '',
            'top_risk_description' => $top['description'] ?? '',
        ];
    }

    /**
     * Compare the current 30-day window with the previous 30-day window.
     * "improving" means the average risk score decreased.
     */
    public function determineTrend(string $module, Carbon $dateRange): string
    {
        $window = 30;
        $currentEnd = $dateRange->copy()->endOfDay();
        $currentStart = $currentEnd->copy()->subDays($window - 1)->startOfDay();
        $previousEnd = $currentStart->copy()->subSecond();
        $previousStart = $previousEnd->copy()->subDays($window - 1)->startOfDay();

        $currentScores = [];
        $previousScores = [];

        foreach ($this->trendRecords($module) as $record) {
            if ((string) ($record->module->technical_key ?? '') !== $module) {
                continue;
            }

            $date = $this->recordDate($record);
            if ($date === null) {
                continue;
            }

            $inCurrent = $date->betweenIncluded($currentStart, $currentEnd);
            $inPrevious = $date->betweenIncluded($previousStart, $previousEnd);
            if (!$inCurrent && !$inPrevious) {
                continue;
            }

            foreach ($this->register($record) as $risk) {
                if (!is_array($risk)) {
                    continue;
                }
                $score = $this->score($risk);
                if ($score === null) {
                    continue;
                }
                if (!empty($this->activeFilters['risk_level'])
                    && $this->level($risk, $score) !== strtolower((string) $this->activeFilters['risk_level'])) {
                    continue;
                }
                if ($inCurrent) {
                    $currentScores[] = $score;
                } else {
                    $previousScores[] = $score;
                }
            }
        }

        if ($currentScores === [] || $previousScores === []) {
            return 'stable';
        }

        $current = array_sum($currentScores) / count($currentScores);
        $previous = array_sum($previousScores) / count($previousScores);

        if ($current < $previous) {
            return 'improving';
        }
        if ($current > $previous) {
            return 'declining';
        }

        return 'stable';
    }

    /** @return array<int, Record> */
    private function trendRecords(string $module): array
    {
        if ($this->currentUser === null) {
            return $this->scopedRecords;
        }

        $moduleId = IsoCatalogModule::where('technical_key', $module)->value('id');
        if ($moduleId === null) {
            return [];
        }

        $query = Record::query()->where('module_id', $moduleId)->with('module');
        $query = $this->scopeService->applyScope($query, $this->currentUser);

        // Keep department/process filters consistent with the summary table,
        // but ignore date_from/date_to because the trend defines its own windows.
        if (!empty($this->activeFilters['department'])) {
            $query->where('common_department', (string) $this->activeFilters['department']);
        }
        if (!empty($this->activeFilters['process'])) {
            $query->where('common_process', (string) $this->activeFilters['process']);
        }

        return $query->orderBy('id')->get()->all();
    }

    /** @return array<int, mixed> */
    private function register(Record $record): array
    {
        $register = $record->record_data['plan_risk_register'] ?? [];
        if (is_string($register)) {
            $decoded = json_decode($register, true);
            $register = is_array($decoded) ? $decoded : [];
        }

        return is_array($register) ? $register : [];
    }

    /** @param array<string, mixed> $risk */
    private function score(array $risk): ?float
    {
        if (isset($risk['risk_score']) && is_numeric($risk['risk_score'])) {
            return (float) $risk['risk_score'];
        }
        if (isset($risk['likelihood'], $risk['impact']) && is_numeric($risk['likelihood']) && is_numeric($risk['impact'])) {
            return (float) $risk['likelihood'] * (float) $risk['impact'];
        }

        return null;
    }

    /** @param array<string, mixed> $risk */
    private function level(array $risk, ?float $score): string
    {
        $level = strtolower((string) ($risk['risk_level'] ?? ''));
        if (in_array($level, ['low', 'medium', 'high', 'critical'], true)) {
            return $level;
        }
        if ($score === null) {
            return 'low';
        }
        if ($score <= 4) {
            return 'low';
        }
        if ($score <= 9) {
            return 'medium';
        }
        if ($score <= 15) {
            return 'high';
        }

        return 'critical';
    }

    private function recordDate(Record $record): ?Carbon
    {
        $created = $record->common_created_date ?? $record->created_at;
        if ($created === null) {
            return null;
        }

        return $created instanceof Carbon ? $created->copy() : Carbon::parse((string) $created);
    }

    private function hasRecordsFor(string $module): bool
    {
        foreach ($this->scopedRecords as $record) {
            if ((string) ($record->module->technical_key ?? '') === $module) {
                return true;
            }
        }

        return false;
    }
}

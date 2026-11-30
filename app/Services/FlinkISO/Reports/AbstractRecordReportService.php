<?php

namespace App\Services\FlinkISO\Reports;

use App\Models\FlinkISO\Record;
use App\Policies\RecordPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Shared SQL scoping/filtering and stable report payload for M11 record reports. */
abstract class AbstractRecordReportService
{
    protected string $reportId = '';
    protected string $title = '';
    /** @var array<string,string> technical key => display label */
    protected array $columns = [];

    public function __construct(protected readonly RecordPolicy $policy) {}

    public function build($user, array $filters = []): array
    {
        $query = $this->query($user, $filters);
        $records = $query->get();
        $rows = $records->map(function (Record $record) {
            $row = [
                'technical_key' => $record->technical_key,
                'status' => $record->status,
                'common_status' => $record->status,
                'department' => $record->common_department,
                'process' => $record->common_process,
                'module' => $record->module?->technical_key,
                'standard' => $record->standard?->code,
                'edition' => $record->edition?->version_year,
                'common_created_date' => $record->common_created_date?->toDateString(),
            ];
            foreach (array_keys($this->columns) as $key) {
                $row[$key] = $key === 'common_status' ? $record->status : data_get($record->record_data, $key, $record->getAttribute($key));
            }
            return $row;
        })->values();
        $rows = $this->filterJsonFields($rows, $filters);
        return [
            'report_id' => $this->reportId, 'title' => __($this->title), 'generated_at' => now()->toIso8601String(),
            'filters' => $filters, 'columns' => $this->columns, 'record_count' => $rows->count(),
            'summary' => $this->summarize($rows), 'rows' => $rows->all(),
        ];
    }

    public function query($user, array $filters = []): Builder
    {
        $query = $this->policy->scopeForUser($user, Record::query())->with(['module', 'standard', 'edition']);
        foreach (['department' => 'common_department', 'process' => 'common_process', 'module_id' => 'module_id', 'status' => 'status'] as $input => $column) {
            if (isset($filters[$input]) && $filters[$input] !== '') $query->where($column, $filters[$input]);
        }
        return $query->orderByDesc('updated_at');
    }

    protected function filterJsonFields($rows, array $filters)
    {
        $key = $this->jsonFilterKey();
        if ($key && !empty($filters[$key])) $rows = $rows->filter(fn($row) => (string)($row[$key] ?? '') === (string)$filters[$key]);
        $dateKey = $this->dateField();
        if ($dateKey && (!empty($filters['date_from']) || !empty($filters['date_to']))) {
            $rows = $rows->filter(function ($row) use ($dateKey, $filters) {
                $value = $row[$dateKey] ?? null;
                if (!$value) return false;
                try { $date = Carbon::parse($value)->toDateString(); } catch (\Throwable $e) { return false; }
                return (empty($filters['date_from']) || $date >= Carbon::parse($filters['date_from'])->toDateString())
                    && (empty($filters['date_to']) || $date <= Carbon::parse($filters['date_to'])->toDateString());
            });
        }
        return $rows->values();
    }

    protected function jsonFilterKey(): ?string { return null; }
    protected function dateField(): ?string { return 'common_created_date'; }
    protected function summarize($rows): array { return ['by_status' => $this->counts($rows, 'status'), 'by_department' => $this->counts($rows, 'department')]; }
    protected function counts($rows, string $key): array { return $rows->groupBy(fn($row) => (string)($row[$key] ?? ''))->map(fn($group) => $group->count())->all(); }
}

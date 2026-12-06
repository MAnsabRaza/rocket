<?php
namespace App\Services\FlinkISO\Reports;

class KpiReportService extends AbstractRecordReportService
{
    protected string $reportId = 'RPT-KPI-01';
    protected string $title = 'flinkiso.reports.kpi';
    protected array $columns = ['kpi_name'=>'KPI','kpi_target'=>'Target','kpi_actual'=>'Actual','kpi_measurement_date'=>'Measurement date','kpi_threshold'=>'Threshold','kpi_trend'=>'Trend','common_responsible_person'=>'Responsible person'];
    protected function summarize($rows): array { return parent::summarize($rows) + ['threshold_alerts' => $rows->filter(fn($row) => isset($row['kpi_actual'], $row['kpi_threshold']) && is_numeric($row['kpi_actual']) && is_numeric($row['kpi_threshold']) && (float)$row['kpi_actual'] < (float)$row['kpi_threshold'])->count()]; }
}

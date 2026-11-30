<?php
namespace App\Services\FlinkISO\Reports;

class RiskReportService extends AbstractRecordReportService
{
    protected string $reportId = 'RPT-RISK-01';
    protected string $title = 'flinkiso.reports.risk';
    protected array $columns = ['plan_risk_register'=>'Risk register','plan_opportunity_register'=>'Opportunity register','common_risk_level'=>'Risk level','common_responsible_person'=>'Responsible person','common_department'=>'Department','common_process'=>'Process','common_status'=>'Status'];
    protected function summarize($rows): array { return parent::summarize($rows) + ['by_risk_level' => $this->counts($rows, 'common_risk_level'), 'mitigation_status' => $this->counts($rows, 'plan_mitigation_status')]; }
}

<?php
namespace App\Services\FlinkISO\Reports;

class ComplianceReportService extends AbstractRecordReportService
{
    protected string $reportId = 'RPT-COMPLIANCE-01';
    protected string $title = 'flinkiso.reports.compliance';
    protected array $columns = ['compenv_requirement_source'=>'Requirement source','compenv_legal_reference'=>'Legal reference','compenv_compliance_status'=>'Compliance status','compenv_evaluation_date'=>'Evaluation date','compenv_evaluator'=>'Evaluator','compenv_noncompliance_action'=>'Noncompliance action','compenv_next_review_date'=>'Next review date'];
    protected function jsonFilterKey(): ?string { return 'compenv_compliance_status'; }
    protected function dateField(): ?string { return 'compenv_evaluation_date'; }
    protected function summarize($rows): array
    {
        $total = max(1, $rows->count()); $complete = [];
        foreach (array_keys($this->columns) as $key) $complete[$key] = ['present' => $rows->filter(fn($row) => isset($row[$key]) && $row[$key] !== '')->count(), 'total' => $rows->count(), 'percent' => round(100 * $rows->filter(fn($row) => isset($row[$key]) && $row[$key] !== '')->count() / $total, 1)];
        return parent::summarize($rows) + ['field_completeness' => $complete, 'by_module' => $this->counts($rows, 'module')];
    }
}

<?php
namespace App\Services\FlinkISO\Reports;

class ManagementReviewReportService extends AbstractRecordReportService
{
    protected string $reportId = 'RPT-MANAGEMENT-REVIEW-01';
    protected string $title = 'flinkiso.reports.management_review';
    protected array $columns = ['mgmt_review_date'=>'Meeting date','mgmt_review_chair'=>'Review chair','mgmt_review_inputs'=>'Review inputs','mgmt_review_outputs'=>'Review outputs','mgmt_decisions'=>'Decisions','mgmt_actions_due_date'=>'Actions due date','mgmt_review_status'=>'Review status'];
    protected function dateField(): ?string { return 'mgmt_review_date'; }
    protected function summarize($rows): array { return parent::summarize($rows) + ['overdue_actions' => $rows->filter(fn($row) => !empty($row['mgmt_actions_due_date']) && $row['mgmt_actions_due_date'] < now()->toDateString() && !in_array($row['status'], ['published','archived'], true))->count()]; }
}

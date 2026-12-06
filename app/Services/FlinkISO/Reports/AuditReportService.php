<?php
namespace App\Services\FlinkISO\Reports;

class AuditReportService extends AbstractRecordReportService
{
    protected string $reportId = 'RPT-AUDIT-01';
    protected string $title = 'flinkiso.reports.audit';
    protected array $columns = ['aud_audit_id'=>'Audit ID','aud_audit_date'=>'Audit date','aud_audit_scope'=>'Audit scope','aud_audit_criteria'=>'Audit criteria','aud_lead_auditor'=>'Lead auditor','aud_audit_findings'=>'Findings','aud_finding_classification'=>'Finding classification'];
    protected function dateField(): ?string { return 'aud_audit_date'; }
    protected function summarize($rows): array { return parent::summarize($rows) + ['by_finding_classification' => $this->counts($rows, 'aud_finding_classification')]; }
}

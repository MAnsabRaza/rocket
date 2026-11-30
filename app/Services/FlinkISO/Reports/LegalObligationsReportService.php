<?php
namespace App\Services\FlinkISO\Reports;
class LegalObligationsReportService extends AbstractRecordReportService
{
    protected string $reportId='RPT-LEGAL-01'; protected string $title='Legal and Compliance Obligations Register';
    protected array $columns=['compenv_requirement_source'=>'Requirement source','compenv_legal_reference'=>'Legal reference','env_aspect_legal_requirement'=>'Environmental legal requirement','env_aspect_name'=>'Aspect name','compenv_compliance_status'=>'Compliance status','compenv_next_review_date'=>'Next review date'];
    protected function jsonFilterKey(): ?string { return 'compenv_compliance_status'; }
}

<?php
namespace App\Services\FlinkISO\Reports;
class DocumentRegisterReportService extends AbstractRecordReportService
{
    protected string $reportId='RPT-DOC-REGISTER'; protected string $title='Controlled Document Register';
    protected array $columns=['qms_doc_code'=>'Document code','qms_doc_title'=>'Title','qms_doc_type'=>'Type','common_version'=>'Version','common_status'=>'Status','common_responsible_person'=>'Responsible person','common_effective_date'=>'Effective date','common_review_date'=>'Review date','common_expiry_date'=>'Expiry date','qms_doc_confidentiality'=>'Confidentiality'];
}

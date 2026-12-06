<?php
namespace App\Services\FlinkISO\Reports;

class NonconformityReportService extends AbstractRecordReportService
{
    protected string $reportId = 'RPT-NC-01';
    protected string $title = 'flinkiso.reports.nonconformity';
    protected array $columns = ['nc_reference'=>'Reference','nc_description'=>'Description','nc_detected_date'=>'Detected date','nc_source'=>'Source','nc_disposition'=>'Disposition','nc_correction_action'=>'Correction action','nc_verification_result'=>'Verification result','common_responsible_person'=>'Responsible person','common_risk_level'=>'Risk level','common_status'=>'Status'];
    protected function dateField(): ?string { return 'nc_detected_date'; }
    protected function summarize($rows): array { return parent::summarize($rows) + ['by_risk_level' => $this->counts($rows, 'common_risk_level'), 'by_disposition' => $this->counts($rows, 'nc_disposition')]; }
}

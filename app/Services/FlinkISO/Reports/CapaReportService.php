<?php
namespace App\Services\FlinkISO\Reports;
class CapaReportService extends AbstractRecordReportService
{
    protected string $reportId='RPT-CAPA-01'; protected string $title='Corrective Action Tracker';
    protected array $columns=['ca_reference'=>'Reference','ca_problem_description'=>'Problem','ca_root_cause'=>'Root cause','ca_corrective_action'=>'Corrective action','ca_effectiveness_check'=>'Effectiveness check','common_responsible_person'=>'Responsible person','common_due_date'=>'Due date','common_status'=>'Status'];
}

<?php
namespace App\Services\FlinkISO\Reports;
class EnvironmentalAspectReportService extends AbstractRecordReportService
{
    protected string $reportId='RPT-ASPECT-01'; protected string $title='Environmental Aspects Register';
    protected array $columns=['env_aspect_name'=>'Aspect','env_aspect_activity'=>'Activity','env_aspect_aspect_type'=>'Aspect type','env_aspect_impact_severity'=>'Impact severity','env_aspect_condition'=>'Condition','env_aspect_frequency'=>'Frequency','env_aspect_significance_score'=>'Significance score','env_aspect_significant'=>'Significant','env_aspect_control_measure'=>'Control measure','common_risk_level'=>'Risk level'];
}

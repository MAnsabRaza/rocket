<?php

namespace App\Services\IsoCatalog\Reports;

/**
 * M14.2 additive report registry.
 *
 * R1: exactly 3 reports. R2: exactly 3 PDF templates. R3: exact columns only.
 * The M12.6 ReportRegistry is intentionally not modified so its frozen
 * "exactly 8 reports / 7 templates" contracts keep passing.
 */
class AdditionalReportRegistry
{
    public const REPORTS = [
        'RPT-COMPLETENESS-01' => [
            'title' => 'flinkiso.reports.rpt_completeness_01.title',
            'fallback_title' => 'Field Completeness Report',
            'pdf' => 'PDF-COMPLETENESS-REPORT',
            'pdf_header' => 'flinkiso.pdf.pdf_completeness_report.header',
            'orientation' => 'landscape',
            'modules' => [],
            'columns' => [
                'module', 'record_id', 'common_status', 'total_fields', 'filled_fields',
                'missing_fields', 'completeness_percentage', 'last_updated',
            ],
            'filters' => ['module', 'status', 'completeness_threshold'],
            'filter_map' => [],
            'label_prefix' => 'flinkiso.reports.rpt_completeness_01.columns',
            'heat_map' => false,
        ],
        'RPT-KPI-01' => [
            'title' => 'flinkiso.reports.rpt_kpi_01.title',
            'fallback_title' => 'KPI and Threshold Report',
            'pdf' => 'PDF-KPI-REPORT',
            'pdf_header' => 'flinkiso.pdf.pdf_kpi_report.header',
            'orientation' => 'landscape',
            'modules' => ['performance_evaluation'],
            'columns' => [
                'kpi_name', 'kpi_purpose', 'formula', 'unit', 'frequency', 'target_value',
                'actual_value', 'variance', 'threshold_status', 'responsible_role', 'last_measured',
            ],
            'filters' => ['kpi_name', 'threshold_status', 'frequency', 'responsible_role'],
            'filter_map' => [],
            'label_prefix' => 'flinkiso.reports.rpt_kpi_01.columns',
            'heat_map' => false,
        ],
        'RPT-RISK-SUMMARY-01' => [
            'title' => 'flinkiso.reports.rpt_risk_summary_01.title',
            'fallback_title' => 'Risk Summary Report',
            'pdf' => 'PDF-RISK-SUMMARY-REPORT',
            'pdf_header' => 'flinkiso.pdf.pdf_risk_summary_report.header',
            'orientation' => 'landscape',
            'modules' => ['planning'],
            'columns' => [
                'module', 'total_risks', 'low_count', 'medium_count', 'high_count',
                'critical_count', 'average_risk_score', 'top_risk_owner',
                'top_risk_description', 'trend',
            ],
            'filters' => ['module', 'risk_level', 'department', 'process', 'date_range'],
            'filter_map' => [
                'risk_level' => 'risk_level',
                'department' => 'common_department',
                'process' => 'common_process',
                'date_range' => 'date_range:common_created_date',
            ],
            'label_prefix' => 'flinkiso.reports.rpt_risk_summary_01.columns',
            'heat_map' => true,
        ],
    ];

    /** @return array<string, string> */
    public static function pdfTemplates(): array
    {
        return [
            'PDF-COMPLETENESS-REPORT' => 'completeness-report',
            'PDF-KPI-REPORT' => 'kpi-report',
            'PDF-RISK-SUMMARY-REPORT' => 'risk-summary-report',
        ];
    }
}

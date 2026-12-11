<?php

/**
 * Additive M14 translations. Kept outside lang/en/flinkiso.php so the frozen
 * M13 test which counts the original seven PDF namespaces remains intact.
 */
return [
    'reports' => [
        'rpt_completeness_01' => [
            'title' => 'Field Completeness Report',
            'columns' => [
                'module' => 'Module',
                'record_id' => 'Record ID',
                'common_status' => 'Status',
                'total_fields' => 'Total Fields',
                'filled_fields' => 'Filled Fields',
                'missing_fields' => 'Missing Fields',
                'completeness_percentage' => 'Completeness %',
                'last_updated' => 'Last Updated',
            ],
        ],
        'rpt_kpi_01' => [
            'title' => 'KPI and Threshold Report',
            'columns' => [
                'kpi_name' => 'KPI Name',
                'kpi_purpose' => 'KPI Purpose',
                'formula' => 'Formula',
                'unit' => 'Unit',
                'frequency' => 'Frequency',
                'target_value' => 'Target Value',
                'actual_value' => 'Actual Value',
                'variance' => 'Variance %',
                'threshold_status' => 'Threshold Status',
                'responsible_role' => 'Responsible Role',
                'last_measured' => 'Last Measured',
            ],
        ],
        'rpt_risk_summary_01' => [
            'title' => 'Risk Summary Report',
            'columns' => [
                'module' => 'Module',
                'total_risks' => 'Total Risks',
                'low_count' => 'Low',
                'medium_count' => 'Medium',
                'high_count' => 'High',
                'critical_count' => 'Critical',
                'average_risk_score' => 'Average Risk Score',
                'top_risk_owner' => 'Top Risk Owner',
                'top_risk_description' => 'Top Risk Description',
                'trend' => 'Trend',
            ],
            'levels' => [
                'low' => 'Low',
                'medium' => 'Medium',
                'high' => 'High',
                'critical' => 'Critical',
            ],
        ],
    ],
    'pdf' => [
        'meta' => [
            'document_version' => 'Document version',
            'catalog_version' => 'Catalog version',
            'approval' => 'Approval',
            'approved_by' => 'Approved by',
            'approval_date' => 'Approval date',
            'signatures' => 'Signatures',
            'signatory_name' => 'Name',
            'signatory_title' => 'Title',
            'signature_date' => 'Date',
            'signature_image' => 'Signature',
            'page' => 'Page',
            'of' => 'of',
            'not_available' => '—',
        ],
        'pdf_completeness_report' => ['header' => 'Field Completeness Report PDF'],
        'pdf_kpi_report' => ['header' => 'KPI and Threshold Report PDF'],
        'pdf_risk_summary_report' => ['header' => 'Risk Summary Report PDF'],
    ],
];

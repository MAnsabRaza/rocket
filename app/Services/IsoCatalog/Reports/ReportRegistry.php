<?php

namespace App\Services\IsoCatalog\Reports;

/**
 * M12.6 frozen report registry.
 *
 * R1 exactly 8 reports; R2 exactly 7 PDF templates; R3 exact technical-key
 * columns from M11 Section 5.1. Technical keys are the single source of truth;
 * translations only affect display labels.
 */
class ReportRegistry
{
    public const REPORTS = [
        'RPT-COMPLIANCE-01' => [
            'title' => 'flinkiso.reports.rpt_compliance_01.title',
            'fallback_title' => 'Compliance Status Report',
            'pdf' => 'PDF-COMPLIANCE-REPORT',
            'pdf_header' => 'flinkiso.pdf.pdf_compliance_report.header',
            'orientation' => 'landscape',
            'modules' => ['compliance_evaluation'],
            'columns' => ['compenv_requirement_source', 'compenv_legal_reference', 'compenv_compliance_status', 'compenv_evaluation_date', 'compenv_evaluator', 'compenv_noncompliance_action', 'compenv_next_review_date', 'common_status'],
            'filters' => ['compliance_status', 'evaluation_date_range', 'department'],
            'filter_map' => [
                'compliance_status' => 'compenv_compliance_status',
                'evaluation_date_range' => 'date_range:compenv_evaluation_date',
                'department' => 'common_department',
            ],
        ],
        'RPT-LEGAL-01' => [
            'title' => 'flinkiso.reports.rpt_legal_01.title',
            'fallback_title' => 'Legal and Compliance Obligations Register',
            'pdf' => 'PDF-COMPLIANCE-REPORT',
            'pdf_header' => 'flinkiso.pdf.pdf_compliance_report.header',
            'orientation' => 'landscape',
            'modules' => ['compliance_evaluation', 'environmental_aspects'],
            'union' => true,
            'columns' => ['compenv_requirement_source', 'compenv_legal_reference', 'env_aspect_legal_requirement', 'env_aspect_name', 'compenv_compliance_status', 'compenv_next_review_date'],
            'filters' => ['requirement_source', 'compliance_status', 'next_review_due'],
            'filter_map' => [
                'requirement_source' => 'compenv_requirement_source',
                'compliance_status' => 'compenv_compliance_status',
                'next_review_due' => 'due:compenv_next_review_date',
            ],
        ],
        'RPT-DOC-REGISTER' => [
            'title' => 'flinkiso.reports.rpt_doc_register.title',
            'fallback_title' => 'Controlled Document Register',
            'pdf' => 'PDF-DOC-REGISTER',
            'pdf_header' => 'flinkiso.pdf.pdf_doc_register.header',
            'orientation' => 'landscape',
            'modules' => ['documented_information'],
            'columns' => ['qms_doc_code', 'qms_doc_title', 'qms_doc_type', 'common_version', 'common_status', 'common_responsible_person', 'common_effective_date', 'common_review_date', 'common_expiry_date', 'qms_doc_confidentiality'],
            'filters' => ['status', 'type', 'department', 'expiring_within_N_days'],
            'filter_map' => [
                'status' => 'common_status',
                'type' => 'qms_doc_type',
                'department' => 'common_department',
                'expiring_within_N_days' => 'expiring:common_expiry_date',
            ],
        ],
        'RPT-RISK-01' => [
            'title' => 'flinkiso.reports.rpt_risk_01.title',
            'fallback_title' => 'Risk and Opportunity Register',
            'pdf' => 'PDF-RISK-REGISTER',
            'pdf_header' => 'flinkiso.pdf.pdf_risk_register.header',
            'orientation' => 'landscape',
            'modules' => ['planning'],
            'columns' => ['plan_risk_register', 'plan_opportunity_register', 'common_risk_level', 'common_responsible_person', 'common_department', 'common_process', 'common_status'],
            'filters' => ['risk_level', 'department', 'process', 'status'],
            'heat_map' => true,
            'filter_map' => [
                'risk_level' => 'common_risk_level',
                'department' => 'common_department',
                'process' => 'common_process',
                'status' => 'common_status',
            ],
        ],
        'RPT-NC-01' => [
            'title' => 'flinkiso.reports.rpt_nc_01.title',
            'fallback_title' => 'Nonconformity Log',
            'pdf' => 'PDF-NC-REPORT',
            'pdf_header' => 'flinkiso.pdf.pdf_nc_report.header',
            'orientation' => 'landscape',
            'modules' => ['nonconforming_output'],
            'columns' => ['nc_reference', 'nc_description', 'nc_detected_date', 'nc_source', 'nc_disposition', 'nc_correction_action', 'nc_verification_result', 'common_responsible_person', 'common_risk_level', 'common_status'],
            'filters' => ['detected_date_range', 'source', 'disposition', 'status'],
            'filter_map' => [
                'detected_date_range' => 'date_range:nc_detected_date',
                'source' => 'nc_source',
                'disposition' => 'nc_disposition',
                'status' => 'common_status',
            ],
        ],
        'RPT-AUDIT-01' => [
            'title' => 'flinkiso.reports.rpt_audit_01.title',
            'fallback_title' => 'Internal Audit Findings Summary',
            'pdf' => 'PDF-AUDIT-REPORT',
            'pdf_header' => 'flinkiso.pdf.pdf_audit_report.header',
            'orientation' => 'portrait',
            'modules' => ['internal_audit'],
            'columns' => ['aud_audit_id', 'aud_audit_date', 'aud_audit_scope', 'aud_audit_criteria', 'aud_lead_auditor', 'aud_audit_findings', 'aud_finding_classification'],
            'filters' => ['audit_date_range', 'finding_type', 'process'],
            'filter_map' => [
                'audit_date_range' => 'date_range:aud_audit_date',
                'finding_type' => 'aud_finding_classification',
                'process' => 'common_process',
            ],
        ],
        'RPT-CAPA-01' => [
            'title' => 'flinkiso.reports.rpt_capa_01.title',
            'fallback_title' => 'Corrective Action Tracker',
            'pdf' => 'PDF-CAPA-REPORT',
            'pdf_header' => 'flinkiso.pdf.pdf_capa_report.header',
            'orientation' => 'landscape',
            'modules' => ['corrective_action'],
            'columns' => ['ca_reference', 'ca_problem_description', 'ca_root_cause', 'ca_corrective_action', 'ca_effectiveness_check', 'common_responsible_person', 'common_due_date', 'common_status'],
            'filters' => ['status', 'overdue', 'responsible_person'],
            'filter_map' => [
                'status' => 'common_status',
                'overdue' => 'overdue:common_due_date',
                'responsible_person' => 'common_responsible_person',
            ],
        ],
        'RPT-ASPECT-01' => [
            'title' => 'flinkiso.reports.rpt_aspect_01.title',
            'fallback_title' => 'Environmental Aspects Register',
            'pdf' => 'PDF-ASPECT-REGISTER',
            'pdf_header' => 'flinkiso.pdf.pdf_aspect_register.header',
            'orientation' => 'landscape',
            'modules' => ['environmental_aspects'],
            'columns' => ['env_aspect_name', 'env_aspect_activity', 'env_aspect_aspect_type', 'env_aspect_impact_severity', 'env_aspect_condition', 'env_aspect_frequency', 'env_aspect_significance_score', 'env_aspect_significant', 'env_aspect_control_measure', 'common_risk_level'],
            'filters' => ['aspect_type', 'severity', 'significant_only'],
            'filter_map' => [
                'aspect_type' => 'env_aspect_aspect_type',
                'severity' => 'env_aspect_impact_severity',
                'significant_only' => 'truthy:env_aspect_significant',
            ],
        ],
    ];

    /** @return array<string, string> */
    public static function pdfTemplates(): array
    {
        return [
            'PDF-DOC-REGISTER' => 'doc-register',
            'PDF-RISK-REGISTER' => 'risk-register',
            'PDF-NC-REPORT' => 'nc-report',
            'PDF-AUDIT-REPORT' => 'audit-report',
            'PDF-CAPA-REPORT' => 'capa-report',
            'PDF-ASPECT-REGISTER' => 'aspect-register',
            'PDF-COMPLIANCE-REPORT' => 'compliance-report',
        ];
    }
}

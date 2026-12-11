<?php

/**
 * M14.2 Greek translations.
 *
 * Kept separate from the frozen lang/el/flinkiso.php because the M11/M12.2
 * GreekReservationSeeder enforces exactly the 422 reserved keys from
 * docs/M11_Greek_Coverage_Manifest_v1.4.1.csv. AdditionalReportService merges
 * this additive file at runtime under the same flinkiso.* keys, so the frozen
 * manifest stays untouched (see docs/M14.2_... "Greek manifest conflict").
 */
return [
    'reports' => [
        'generated_at' => 'Δημιουργήθηκε στις',
    'generated_by' => 'Δημιουργήθηκε από',
    'confidential' => 'Εμπιστευτικό',
    'rpt_completeness_01' => [
            'title' => 'Έκθεση πληρότητας πεδίων',
            'columns' => [
                'module' => 'Ενότητα',
                'record_id' => 'Αναγνωριστικό εγγραφής',
                'common_status' => 'Κατάσταση',
                'total_fields' => 'Σύνολο πεδίων',
                'filled_fields' => 'Συμπληρωμένα πεδία',
                'missing_fields' => 'Κενά πεδία',
                'completeness_percentage' => 'Ποσοστό πληρότητας',
                'last_updated' => 'Τελευταία ενημέρωση',
            ],
        ],
        'rpt_kpi_01' => [
            'title' => 'Έκθεση KPI και ορίων',
            'columns' => [
                'kpi_name' => 'Όνομα KPI',
                'kpi_purpose' => 'Σκοπός KPI',
                'formula' => 'Τύπος',
                'unit' => 'Μονάδα',
                'frequency' => 'Συχνότητα',
                'target_value' => 'Τιμή-στόχος',
                'actual_value' => 'Πραγματική τιμή',
                'variance' => 'Απόκλιση %',
                'threshold_status' => 'Κατάσταση ορίου',
                'responsible_role' => 'Υπεύθυνος ρόλος',
                'last_measured' => 'Τελευταία μέτρηση',
            ],
        ],
        'rpt_risk_summary_01' => [
            'title' => 'Σύνοψη κινδύνων',
            'columns' => [
                'module' => 'Ενότητα',
                'total_risks' => 'Σύνολο κινδύνων',
                'low_count' => 'Χαμηλοί',
                'medium_count' => 'Μεσαίοι',
                'high_count' => 'Υψηλοί',
                'critical_count' => 'Κρίσιμοι',
                'average_risk_score' => 'Μέση βαθμολογία κινδύνου',
                'top_risk_owner' => 'Ιδιοκτήτης κορυφαίου κινδύνου',
                'top_risk_description' => 'Περιγραφή κορυφαίου κινδύνου',
                'trend' => 'Τάση',
            ],
            'levels' => [
                'low' => 'Χαμηλός',
                'medium' => 'Μεσαίος',
                'high' => 'Υψηλός',
                'critical' => 'Κρίσιμος',
            ],
        ],
    ],
    'pdf' => [
        'meta' => [
            'document_version' => 'Έκδοση εγγράφου',
            'catalog_version' => 'Έκδοση καταλόγου',
            'approval' => 'Έγκριση',
            'approved_by' => 'Εγκρίθηκε από',
            'approval_date' => 'Ημερομηνία έγκρισης',
            'signatures' => 'Υπογραφές',
            'signatory_name' => 'Όνομα',
            'signatory_title' => 'Τίτλος',
            'signature_date' => 'Ημερομηνία',
            'signature_image' => 'Υπογραφή',
            'page' => 'Σελίδα',
            'of' => 'από',
            'not_available' => '—',
        ],
        'pdf_completeness_report' => ['header' => 'PDF Έκθεσης πληρότητας πεδίων'],
        'pdf_kpi_report' => ['header' => 'PDF Έκθεσης KPI και ορίων'],
        'pdf_risk_summary_report' => ['header' => 'PDF Σύνοψης κινδύνων'],
    ],
];

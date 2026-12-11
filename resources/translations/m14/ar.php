<?php

/** Additive M14 Arabic translations; original M12/M13 Arabic keys stay intact. */
return [
    'reports' => [
        'rpt_completeness_01' => [
            'title' => 'تقرير اكتمال الحقول',
            'columns' => [
                'module' => 'الوحدة',
                'record_id' => 'معرف السجل',
                'common_status' => 'الحالة',
                'total_fields' => 'إجمالي الحقول',
                'filled_fields' => 'الحقول المكتملة',
                'missing_fields' => 'الحقول الناقصة',
                'completeness_percentage' => 'نسبة الاكتمال',
                'last_updated' => 'آخر تحديث',
            ],
        ],
        'rpt_kpi_01' => [
            'title' => 'تقرير مؤشرات الأداء والحدود',
            'columns' => [
                'kpi_name' => 'اسم مؤشر الأداء',
                'kpi_purpose' => 'غرض مؤشر الأداء',
                'formula' => 'المعادلة',
                'unit' => 'الوحدة',
                'frequency' => 'التكرار',
                'target_value' => 'القيمة المستهدفة',
                'actual_value' => 'القيمة الفعلية',
                'variance' => 'الانحراف',
                'threshold_status' => 'حالة الحد',
                'responsible_role' => 'الدور المسؤول',
                'last_measured' => 'آخر قياس',
            ],
        ],
        'rpt_risk_summary_01' => [
            'title' => 'تقرير ملخص المخاطر',
            'columns' => [
                'module' => 'الوحدة',
                'total_risks' => 'إجمالي المخاطر',
                'low_count' => 'منخفض',
                'medium_count' => 'متوسط',
                'high_count' => 'مرتفع',
                'critical_count' => 'حرج',
                'average_risk_score' => 'متوسط درجة المخاطر',
                'top_risk_owner' => 'مالك أعلى خطر',
                'top_risk_description' => 'وصف أعلى خطر',
                'trend' => 'الاتجاه',
            ],
            'levels' => [
                'low' => 'منخفض',
                'medium' => 'متوسط',
                'high' => 'مرتفع',
                'critical' => 'حرج',
            ],
        ],
    ],
    'pdf' => [
        'meta' => [
            'document_version' => 'إصدار المستند',
            'catalog_version' => 'إصدار الكتالوج',
            'approval' => 'الموافقة',
            'approved_by' => 'تمت الموافقة بواسطة',
            'approval_date' => 'تاريخ الموافقة',
            'signatures' => 'التوقيعات',
            'signatory_name' => 'الاسم',
            'signatory_title' => 'المسمى الوظيفي',
            'signature_date' => 'التاريخ',
            'signature_image' => 'التوقيع',
            'page' => 'صفحة',
            'of' => 'من',
            'not_available' => '—',
        ],
        'pdf_completeness_report' => ['header' => 'PDF تقرير اكتمال الحقول'],
        'pdf_kpi_report' => ['header' => 'PDF تقرير مؤشرات الأداء والحدود'],
        'pdf_risk_summary_report' => ['header' => 'PDF تقرير ملخص المخاطر'],
    ],
];

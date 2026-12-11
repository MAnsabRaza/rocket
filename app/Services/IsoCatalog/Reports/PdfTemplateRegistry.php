<?php

namespace App\Services\IsoCatalog\Reports;

use RuntimeException;

/**
 * M14.3 canonical list of the 10 PDF templates.
 *
 * This is additive: ReportRegistry (7 M12.6 templates) and
 * AdditionalReportRegistry (3 M14.2 templates) stay frozen. The renderer and
 * tests use this registry to prove the union is exactly the 10 required
 * templates and to resolve their Blade views.
 */
class PdfTemplateRegistry
{
    /** @var array<string, string> template id => Blade view */
    public const TEMPLATES = [
        'PDF-DOC-REGISTER' => 'doc-register',
        'PDF-RISK-REGISTER' => 'risk-register',
        'PDF-NC-REPORT' => 'nc-report',
        'PDF-AUDIT-REPORT' => 'audit-report',
        'PDF-CAPA-REPORT' => 'capa-report',
        'PDF-ASPECT-REGISTER' => 'aspect-register',
        'PDF-COMPLIANCE-REPORT' => 'compliance-report',
        'PDF-COMPLETENESS-REPORT' => 'completeness-report',
        'PDF-KPI-REPORT' => 'kpi-report',
        'PDF-RISK-SUMMARY-REPORT' => 'risk-summary-report',
    ];

    /** @return array<string, string> */
    public static function all(): array
    {
        return self::TEMPLATES;
    }

    /** @return array<int, string> */
    public static function ids(): array
    {
        return array_keys(self::TEMPLATES);
    }

    public static function view(string $templateId): string
    {
        return self::TEMPLATES[$templateId] ?? throw new RuntimeException("Unknown PDF template {$templateId}.");
    }
}

<?php

namespace App\Http\Controllers\IsoCatalog;

use App\Http\Controllers\Controller;
use App\Services\IsoCatalog\Reports\AdditionalReportService;
use App\Services\IsoCatalog\Reports\AuditFindingsReportService;
use App\Services\IsoCatalog\Reports\ComplianceStatusReportService;
use App\Services\IsoCatalog\Reports\CorrectiveActionTrackerService;
use App\Services\IsoCatalog\Reports\DocumentRegisterReportService;
use App\Services\IsoCatalog\Reports\EnvironmentalAspectsReportService;
use App\Services\IsoCatalog\Reports\FieldCompletenessReportService;
use App\Services\IsoCatalog\Reports\KpiThresholdReportService;
use App\Services\IsoCatalog\Reports\LegalComplianceRegisterService;
use App\Services\IsoCatalog\Reports\NonconformityLogReportService;
use App\Services\IsoCatalog\Reports\ReportRegistry;
use App\Services\IsoCatalog\Reports\RiskOpportunityReportService;
use App\Services\IsoCatalog\Reports\RiskSummaryReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** M12.6 report controller: 8 frozen reports, 3 formats, permission-aware. */
class ReportController extends Controller
{
    private const SERVICES = [
        'RPT-COMPLIANCE-01' => ComplianceStatusReportService::class,
        'RPT-LEGAL-01' => LegalComplianceRegisterService::class,
        'RPT-DOC-REGISTER' => DocumentRegisterReportService::class,
        'RPT-RISK-01' => RiskOpportunityReportService::class,
        'RPT-NC-01' => NonconformityLogReportService::class,
        'RPT-AUDIT-01' => AuditFindingsReportService::class,
        'RPT-CAPA-01' => CorrectiveActionTrackerService::class,
        'RPT-ASPECT-01' => EnvironmentalAspectsReportService::class,
    ];

    public function index(?Request $request = null)
    {
        Gate::authorize('admin_iso_records_export');
        $reports = [];
        foreach (array_keys(ReportRegistry::REPORTS) as $id) {
            $service = $this->service($id);
            $reports[$id] = ['title' => $service->getTitle(), 'columns' => $service->getColumns(), 'filters' => $service->availableFilters(), 'pdf' => $service->getPdfTemplateId()];
        }
        // An explicit HTML format must win even when the browser/client sends
        // an Accept header that Laravel interprets as JSON.
        if ($request && $request->query('format') === 'html') {
            return view('iso-catalog.reports.index', ['reports' => $reports]);
        }

        if ($request && !$request->expectsJson() && $request->query('format') !== 'json') {
            return redirect()->to($request->fullUrlWithQuery(['format' => 'html']));
        }

        return response()->json(['reports' => $reports]);
    }

    /** M14.2 RPT-COMPLETENESS-01. */
    public function completeness(Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        return response()->json(app(FieldCompletenessReportService::class)->build($request->user(), $this->filters($request)));
    }

    public function completenessExport(string $format, Request $request)
    {
        return $this->additionalExport(app(FieldCompletenessReportService::class), 'RPT-COMPLETENESS-01', $format, $request);
    }

    /** M14.2 RPT-KPI-01. */
    public function kpiThreshold(Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        return response()->json(app(KpiThresholdReportService::class)->build($request->user(), $this->filters($request)));
    }

    public function kpiThresholdExport(string $format, Request $request)
    {
        return $this->additionalExport(app(KpiThresholdReportService::class), 'RPT-KPI-01', $format, $request);
    }

    /** M14.2 RPT-RISK-SUMMARY-01. */
    public function riskSummary(Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        return response()->json(app(RiskSummaryReportService::class)->build($request->user(), $this->filters($request)));
    }

    public function riskSummaryExport(string $format, Request $request)
    {
        return $this->additionalExport(app(RiskSummaryReportService::class), 'RPT-RISK-SUMMARY-01', $format, $request);
    }

    public function show(string $reportId, Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        $data = $this->service($reportId)->build($request->user(), $this->filters($request));
        if ($request->query('format') === 'html') {
            return view('iso-catalog.reports.show', [
                'reportId' => $reportId,
                'data' => $data,
                'definition' => ReportRegistry::REPORTS[$reportId] ?? [],
                'query' => $request->query(),
            ]);
        }
        return response()->json($data);
    }

    public function exportCsv(string $reportId, Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        $path = $this->service($reportId)->generateCsv($request->user(), $this->filters($request));
        return response()->download($path, $reportId . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8'])->deleteFileAfterSend(true);
    }

    public function exportXlsx(string $reportId, Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        $path = $this->service($reportId)->generateXlsx($request->user(), $this->filters($request));
        return response()->download($path, $reportId . '.xlsx')->deleteFileAfterSend(true);
    }

    public function exportPdf(string $reportId, Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        $path = $this->service($reportId)->generatePdf($request->user(), $this->filters($request));
        return response()->download($path, $reportId . '.pdf')->deleteFileAfterSend(true);
    }

    private function additionalExport(AdditionalReportService $service, string $reportId, string $format, Request $request)
    {
        Gate::authorize('admin_iso_records_export');

        $user = $request->user();
        $filters = $this->filters($request);
        $path = match ($format) {
            'csv' => $service->generateCsv($user, $filters),
            'xlsx' => $service->generateXlsx($user, $filters),
            'pdf' => $service->generatePdf($user, $filters),
            default => abort(404),
        };
        $headers = $format === 'csv' ? ['Content-Type' => 'text/csv; charset=UTF-8'] : [];

        return response()->download($path, $reportId . '.' . $format, $headers)->deleteFileAfterSend(true);
    }

    private function service(string $reportId)
    {
        $class = self::SERVICES[$reportId] ?? abort(404);
        return app($class);
    }

    private function filters(Request $request): array
    {
        return $request->only([
            'status', 'type', 'department', 'process', 'module_id',
            'compliance_status', 'requirement_source', 'next_review_due',
            'risk_level', 'source', 'disposition', 'finding_type',
            'overdue', 'responsible_person', 'aspect_type', 'severity', 'significant_only',
            'expiring_within_N_days', 'date_from', 'date_to',
            'evaluation_date_range', 'detected_date_range', 'audit_date_range',
            'module', 'completeness_threshold', 'kpi_name', 'threshold_status',
            'frequency', 'responsible_role', 'date_range',
        ]);
    }
}

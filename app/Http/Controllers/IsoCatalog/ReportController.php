<?php

namespace App\Http\Controllers\IsoCatalog;

use App\Http\Controllers\Controller;
use App\Services\IsoCatalog\Reports\AuditFindingsReportService;
use App\Services\IsoCatalog\Reports\ComplianceStatusReportService;
use App\Services\IsoCatalog\Reports\CorrectiveActionTrackerService;
use App\Services\IsoCatalog\Reports\DocumentRegisterReportService;
use App\Services\IsoCatalog\Reports\EnvironmentalAspectsReportService;
use App\Services\IsoCatalog\Reports\LegalComplianceRegisterService;
use App\Services\IsoCatalog\Reports\NonconformityLogReportService;
use App\Services\IsoCatalog\Reports\ReportRegistry;
use App\Services\IsoCatalog\Reports\RiskOpportunityReportService;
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

    public function index()
    {
        Gate::authorize('admin_iso_records_export');
        $reports = [];
        foreach (array_keys(ReportRegistry::REPORTS) as $id) {
            $service = $this->service($id);
            $reports[$id] = ['title' => $service->getTitle(), 'columns' => $service->getColumns(), 'filters' => $service->availableFilters(), 'pdf' => $service->getPdfTemplateId()];
        }
        return response()->json(['reports' => $reports]);
    }

    public function show(string $reportId, Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        $data = $this->service($reportId)->build($request->user(), $this->filters($request));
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
        ]);
    }
}

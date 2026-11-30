<?php

namespace App\Http\Controllers\FlinkISO;

use App\Http\Controllers\Controller;
use App\Services\FlinkISO\PdfGenerationService;
use App\Services\FlinkISO\Reports\AuditReportService;
use App\Services\FlinkISO\Reports\ComplianceReportService;
use App\Services\FlinkISO\Reports\CapaReportService;
use App\Services\FlinkISO\Reports\DocumentRegisterReportService;
use App\Services\FlinkISO\Reports\EnvironmentalAspectReportService;
use App\Services\FlinkISO\Reports\KpiReportService;
use App\Services\FlinkISO\Reports\LegalObligationsReportService;
use App\Services\FlinkISO\Reports\ManagementReviewReportService;
use App\Services\FlinkISO\Reports\NonconformityReportService;
use App\Services\FlinkISO\Reports\RiskReportService;
use App\Services\IsoCatalog\CatalogImportExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class ReportController extends Controller
{
    private const SERVICES = ['compliance'=>ComplianceReportService::class,'legal'=>LegalObligationsReportService::class,'document-register'=>DocumentRegisterReportService::class,'audit'=>AuditReportService::class,'nonconformity'=>NonconformityReportService::class,'capa'=>CapaReportService::class,'risk'=>RiskReportService::class,'environmental-aspect'=>EnvironmentalAspectReportService::class,'kpi'=>KpiReportService::class,'management-review'=>ManagementReviewReportService::class];

    public function index() { Gate::authorize('admin_iso_records_export'); return view('flinkiso.reports.index',['reports'=>array_keys(self::SERVICES)]); }
    public function show(string $report, Request $request)
    {
        Gate::authorize('admin_iso_records_export');
        $data = $this->service($report)->build($request->user(),$this->filters($request));
        return view('flinkiso.reports.show',['report'=>$report,'data'=>$data]);
    }
    public function export(string $report, Request $request, CatalogImportExportService $exchange, PdfGenerationService $pdf)
    {
        Gate::authorize('admin_iso_records_export');
        $data = $this->service($report)->build($request->user(),$this->filters($request));
        $format = strtolower((string)$request->query('format','csv'));
        if ($format === 'pdf') {
            $record = collect($data['rows'])->first() ?? [];
            $edition = $record['edition'] ?? '';
            $catalog = \App\Models\IsoCatalogVersion::query()->where('standard_id', $this->service($report)->query($request->user(),$this->filters($request))->value('standard_id'))->where('status','published')->orderByDesc('version_no')->value('version_no');
            $data += ['locale'=>app()->getLocale(),'user_name'=>$request->user()->name ?? '', 'standard'=>$record['standard'] ?? '', 'edition'=>$edition, 'catalog_version'=>$catalog ?? '', 'report_id'=>$data['report_id'], 'confidentiality'=>__('flinkiso.reports.confidential')];
            $settings = function_exists('getGeneralSettings') ? (array)getGeneralSettings() : [];
            $data['organization'] = $data['organization'] ?? ($settings['site_name'] ?? config('app.name'));
            $template = ['legal'=>'compliance'][$report] ?? $report;
            $path = $pdf->generateFromView($template,$data,'flinkiso-'.$report.'-'.now()->format('Ymd-His'));
            return response()->download($path)->deleteFileAfterSend(true);
        }
        $columns = ['technical_key'=>'Record key','status'=>'Status','department'=>'Department','process'=>'Process','module'=>'Module'] + $data['columns'];
        return $exchange->exportRows($columns,$data['rows'],$request->user(),$format,'flinkiso-'.$report);
    }

    private function service(string $key) { $class=self::SERVICES[$key] ?? abort(404); return app($class); }
    private function filters(Request $request): array { $filters=$request->validate(['date_from'=>'nullable|date','date_to'=>'nullable|date|after_or_equal:date_from','department'=>'nullable|string|max:191','process'=>'nullable|string|max:191','module_id'=>'nullable|integer','status'=>'nullable|string|max:50','compliance_status'=>'nullable|string|max:100']); if(isset($filters['compliance_status'])) $filters['compenv_compliance_status']=$filters['compliance_status']; return $filters; }
}

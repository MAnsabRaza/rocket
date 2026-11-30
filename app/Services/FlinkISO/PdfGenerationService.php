<?php

namespace App\Services\FlinkISO;

use App\Services\ThemedPdfService;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use RuntimeException;

/** A4 report PDF renderer using the existing Rocket mPDF choice (ThemedPdfService/M7). */
class PdfGenerationService
{
    private const VIEWS = [
        'compliance' => 'flinkiso.reports.pdf.compliance-report', 'audit' => 'flinkiso.reports.pdf.audit-report',
        'nonconformity' => 'flinkiso.reports.pdf.nonconformity-report', 'risk' => 'flinkiso.reports.pdf.risk-report',
        'kpi' => 'flinkiso.reports.pdf.kpi-report', 'management-review' => 'flinkiso.reports.pdf.management-review-report',
        'document-register' => 'flinkiso.reports.pdf.document-register-report', 'capa' => 'flinkiso.reports.pdf.capa-report',
        'environmental-aspect' => 'flinkiso.reports.pdf.environmental-aspect-report',
    ];

    public function __construct(private readonly ThemedPdfService $theme) {}

    /** Render an allow-listed report view and persist it on the private local disk. */
    public function generateFromView(string $view, array $data, string $filename): string
    {
        $view = self::VIEWS[$view] ?? throw new RuntimeException('Unknown report PDF template.');
        $locale = (string)($data['locale'] ?? app()->getLocale());
        $rtl = $this->theme->isRtl($locale);
        $content = view($view, $data + ['rtl' => $rtl])->render();
        $title = (string)($data['title'] ?? __('flinkiso.reports.document_title'));
        $tmp = storage_path('app/mpdf_tmp');
        if (!is_dir($tmp) && !mkdir($tmp, 0775, true) && !is_dir($tmp)) throw new RuntimeException('Unable to initialize the PDF temporary directory.');
        $landscape = in_array($data['report_id'] ?? '', ['RPT-DOC-REGISTER','RPT-RISK-01','RPT-NC-01','RPT-CAPA-01','RPT-ASPECT-01'], true);
        $mpdf = new Mpdf(['mode' => 'utf-8', 'format' => $landscape ? 'A4-L' : 'A4', 'tempDir' => $tmp, 'default_font' => 'dejavusans', 'autoScriptToLang' => true, 'autoLangToFont' => true, 'setAutoTopMargin' => 'stretch', 'setAutoBottomMargin' => 'stretch']);
        $mpdf->SetDirectionality($rtl ? 'rtl' : 'ltr');
        $mpdf->SetHTMLHeader('<div style="border-bottom:1px solid #999;font-size:8pt">' . e($data['organization'] ?? '') . ' | ' . e($title) . ' | ' . e($data['standard'] ?? '') . ' ' . e($data['edition'] ?? '') . ' | ' . e($data['catalog_version'] ?? '') . '</div>');
        $footer = '<div style="border-top:1px solid #999;font-size:8pt">' . e(__('flinkiso.reports.generated_at')) . ': ' . e(now()->format('Y-m-d H:i')) . ' | ' . e(__('flinkiso.reports.generated_by')) . ': ' . e((string)($data['user_name'] ?? '')) . ' | ' . e((string)($data['confidentiality'] ?? __('flinkiso.reports.confidential'))) . ' <span style="float:right">{PAGENO} / {nbpg}</span></div>';
        $mpdf->SetHTMLFooter($footer);
        $mpdf->AliasNbPages();
        if (!empty($data['watermark'])) $mpdf->SetWatermarkText((string)$data['watermark'], 0.12);
        $mpdf->showWatermarkText = !empty($data['watermark']);
        // The report view already contains the A4 HTML document shell; write it directly
        // so it is not nested inside the M7 themed wrapper.
        $mpdf->WriteHTML($content);
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '-', basename($filename));
        $path = 'reports/' . trim($safe, '.-') . '.pdf';
        Storage::disk('local')->put($path, $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN));
        return Storage::disk('local')->path($path);
    }
}

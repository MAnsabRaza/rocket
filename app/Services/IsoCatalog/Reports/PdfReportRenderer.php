<?php

namespace App\Services\IsoCatalog\Reports;

use App\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use RuntimeException;

/** M12.6 PDF rendering for the 7 frozen templates via mPDF, enhanced by M14.3 branding/metadata. */
class PdfReportRenderer
{
    public function __construct(
        private readonly PdfViewContextBuilder $contextBuilder,
    ) {}

    public function render(array $payload, User $user): string
    {
        $definition = ReportRegistry::REPORTS[$payload['report_id']] ?? throw new RuntimeException('Unknown M12.6 report.');
        $template = PdfTemplateRegistry::view((string) $definition['pdf']);
        $locale = app()->getLocale();
        $rtl = $locale === 'ar';
        $landscape = ($definition['orientation'] ?? 'landscape') === 'landscape';

        $tmp = storage_path('app/mpdf_tmp');
        if (!is_dir($tmp) && !mkdir($tmp, 0775, true) && !is_dir($tmp)) throw new RuntimeException('Unable to initialize the PDF temporary directory.');

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => $landscape ? 'A4-L' : 'A4', 'tempDir' => $tmp,
            'default_font' => 'dejavusans', 'autoScriptToLang' => true, 'autoLangToFont' => true,
            'setAutoTopMargin' => 'stretch', 'setAutoBottomMargin' => 'stretch',
        ]);
        $mpdf->SetDirectionality($rtl ? 'rtl' : 'ltr');

        $viewData = $this->viewData($payload, $user);
        $mpdf->SetHTMLHeader(view('reports.pdf.common-header', $viewData)->render());
        $mpdf->SetHTMLFooter(view('reports.pdf.common-footer', $viewData)->render());
        $mpdf->AliasNbPages();
        $mpdf->WriteHTML(view('reports.pdf.' . $template, $viewData)->render());

        $dir = storage_path('app/reports/pdf');
        if (!is_dir($dir)) File::makeDirectory($dir, 0755, true, true);
        $path = $dir . DIRECTORY_SEPARATOR . $payload['report_id'] . '-' . $locale . '-' . Str::uuid() . '.pdf';
        file_put_contents($path, $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN));
        return $path;
    }

    /** Exposed for B2/B5/B6 tests and for callers that inspect header/footer data. */
    public function viewData(array $payload, User $user): array
    {
        $definition = ReportRegistry::REPORTS[$payload['report_id']] ?? null;
        $landscape = ($definition['orientation'] ?? 'landscape') === 'landscape';

        return $this->contextBuilder->build($payload, $user, $landscape);
    }
}

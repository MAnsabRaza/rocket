<?php

namespace App\Services\IsoCatalog\Reports;

use App\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use RuntimeException;

/**
 * M14.2 PDF rendering for the 3 additive templates, enhanced by M14.3
 * branding/metadata/signatures through the shared context builder.
 *
 * Kept separate from the frozen M12.6 PdfReportRenderer so the existing 7
 * templates and their registry lookup are not changed (R8).
 */
class AdditionalPdfReportRenderer
{
    public function __construct(
        private readonly PdfViewContextBuilder $contextBuilder,
    ) {}

    public function render(array $payload, User $user): string
    {
        $template = PdfTemplateRegistry::view((string) ($payload['pdf_template'] ?? ''));

        $locale = app()->getLocale();
        $rtl = $locale === 'ar';

        $tmp = storage_path('app/mpdf_tmp');
        if (!is_dir($tmp) && !mkdir($tmp, 0775, true) && !is_dir($tmp)) {
            throw new RuntimeException('Unable to initialize the PDF temporary directory.');
        }

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'tempDir' => $tmp,
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'setAutoTopMargin' => 'stretch',
            'setAutoBottomMargin' => 'stretch',
        ]);
        $mpdf->SetDirectionality($rtl ? 'rtl' : 'ltr');

        $viewData = $this->viewData($payload, $user);
        $mpdf->SetHTMLHeader(view('reports.pdf.common-header', $viewData)->render());
        $mpdf->SetHTMLFooter(view('reports.pdf.common-footer', $viewData)->render());
        $mpdf->AliasNbPages();
        $mpdf->WriteHTML(view('reports.pdf.' . $template, $viewData)->render());

        $dir = storage_path('app/reports/pdf');
        if (!is_dir($dir)) {
            File::makeDirectory($dir, 0755, true, true);
        }

        $path = $dir . DIRECTORY_SEPARATOR . $payload['report_id'] . '-' . $locale . '-' . Str::uuid() . '.pdf';
        file_put_contents($path, $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN));

        return $path;
    }

    /** Exposed for B2/B5/B6 tests and for callers that inspect header/footer data. */
    public function viewData(array $payload, User $user): array
    {
        return $this->contextBuilder->build($payload, $user, true);
    }
}

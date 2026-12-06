<?php

namespace App\Services\IsoCatalog\Reports;

use App\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use RuntimeException;

/** M12.6 PDF rendering for the 7 frozen templates via mPDF (existing Rocket PDF choice). */
class PdfReportRenderer
{
    public function render(array $payload, User $user): string
    {
        $definition = ReportRegistry::REPORTS[$payload['report_id']] ?? throw new RuntimeException('Unknown M12.6 report.');
        $template = ReportRegistry::pdfTemplates()[$definition['pdf']] ?? throw new RuntimeException('Unknown M12.6 PDF template.');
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

        $viewData = $payload + [
            'locale' => $locale, 'rtl' => $rtl, 'landscape' => $landscape,
            'user_name' => $user->full_name ?? $user->name ?? '',
            'organization' => $this->organizationName(),
            'confidentiality' => $this->translate('flinkiso.reports.confidential', 'Confidential'),
        ];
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

    private function organizationName(): string
    {
        $settings = function_exists('getGeneralSettings') ? (array) getGeneralSettings() : [];
        return (string) ($settings['site_name'] ?? config('app.name'));
    }

    private function translate(string $key, string $fallback): string
    {
        $value = __($key);
        if ($value === $key || trim((string) $value) === '') $value = __($key, [], 'en');
        if ($value === $key || trim((string) $value) === '') return $fallback;
        return (string) $value;
    }
}

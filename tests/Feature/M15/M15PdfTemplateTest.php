<?php

namespace Tests\Feature\M15;

use App\Models\IsoContentKpi;
use App\Services\IsoCatalog\PdfMetadataService;
use App\Services\IsoCatalog\Reports\AdditionalPdfReportRenderer;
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
use App\Services\IsoCatalog\Reports\PdfReportRenderer;
use App\Services\IsoCatalog\Reports\PdfTemplateRegistry;
use App\Services\IsoCatalog\Reports\RiskOpportunityReportService;
use App\Services\IsoCatalog\Reports\RiskSummaryReportService;
use App\Services\IsoCatalog\SignatureService;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Tests\TestCase;

/**
 * M15.3 PDF template verification (PDF1-PDF12).
 *
 * Verification only. Renders the real shipped Blade + mPDF pipeline; asserts on
 * the exact HTML handed to mPDF plus the generated `%PDF-` document. No app,
 * migration, seeder or lang change. Content checks are made on rendered output;
 * no external PDF text extractor is installed in the checkout.
 */
class M15PdfTemplateTest extends TestCase
{
    use RefreshDatabase;
    use M15DocumentSupport;

    private User $admin;
    private string $logo;
    private string $tmp;

    /** @var array<string, string> */
    private array $templates = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedM153Catalog();
        $this->admin = $this->m153Admin();
        $this->grantM153Gates($this->admin);
        $this->actingAs($this->admin);
        App::setLocale('en');
        $this->logo = $this->configureM153Branding();
        $this->tmp = $this->m153TmpDir();

        $this->templates = [
            'PDF-DOC-REGISTER' => DocumentRegisterReportService::class,
            'PDF-RISK-REGISTER' => RiskOpportunityReportService::class,
            'PDF-NC-REPORT' => NonconformityLogReportService::class,
            'PDF-AUDIT-REPORT' => AuditFindingsReportService::class,
            'PDF-CAPA-REPORT' => CorrectiveActionTrackerService::class,
            'PDF-ASPECT-REGISTER' => EnvironmentalAspectsReportService::class,
            'PDF-COMPLIANCE-REPORT' => ComplianceStatusReportService::class,
            'PDF-COMPLETENESS-REPORT' => FieldCompletenessReportService::class,
            'PDF-KPI-REPORT' => KpiThresholdReportService::class,
            'PDF-RISK-SUMMARY-REPORT' => RiskSummaryReportService::class,
        ];
    }

    protected function tearDown(): void
    {
        $this->m153CleanTmp($this->tmp);
        @unlink($this->logo);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- PDF1
    public function testPDF1DocRegister(): void
    {
        $this->m153Record('documented_information', 'M15-DOC', [
            'qms_doc_code' => 'DOC-M15-3',
            'qms_doc_title' => 'Quality Manual M15.3',
            'qms_doc_type' => 'procedure',
            'common_version' => '4',
            'status' => 'approved',
            'common_status' => 'approved',
        ], ['common_version' => '4']);

        $rendered = $this->renderTemplate(DocumentRegisterReportService::class);

        $this->assertSame('PDF-DOC-REGISTER', $rendered['template']);
        $this->assertRenderedPdf($rendered);
        foreach (['DOC-M15-3', 'Quality Manual M15.3', 'procedure', '4', 'approved'] as $needle) {
            $this->assertStringContainsString($needle, $rendered['html'], "PDF1 missing {$needle}");
        }
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF2
    public function testPDF2RiskRegister(): void
    {
        $this->m153Record('planning', 'M15-RISK', [
            'plan_quality_objective' => 'Improve safety',
            'plan_risk_register' => [
                ['risk_id' => 'R1', 'description' => 'Supply delay', 'likelihood' => 1, 'impact' => 1, 'risk_score' => 1, 'risk_level' => 'low', 'owner' => 'QA', 'status' => 'open'],
                ['risk_id' => 'R2', 'description' => 'Data loss', 'likelihood' => 5, 'impact' => 5, 'risk_score' => 25, 'risk_level' => 'critical', 'owner' => 'IT', 'status' => 'open'],
            ],
            'common_risk_level' => 'critical',
        ]);

        $rendered = $this->renderTemplate(RiskOpportunityReportService::class);
        $this->assertSame('PDF-RISK-REGISTER', $rendered['template']);
        $this->assertRenderedPdf($rendered);
        $this->assertStringContainsString('Supply delay', $rendered['html']);
        $this->assertStringContainsString('Data loss', $rendered['html']);
        $this->assertStringContainsString('critical=1', $rendered['html'], 'Heat-map summary of common_risk_level.');
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF3
    public function testPDF3NcReport(): void
    {
        $this->m153Record('nonconforming_output', 'M15-NC', [
            'nc_reference' => 'NC-M15-3',
            'nc_description' => 'Product marking nonconformity',
            'nc_detected_date' => '2026-01-10',
            'nc_disposition' => 'rework',
        ]);

        $rendered = $this->renderTemplate(NonconformityLogReportService::class);
        $this->assertRenderedPdf($rendered);
        $this->assertStringContainsString('NC-M15-3', $rendered['html']);
        $this->assertStringContainsString('Product marking nonconformity', $rendered['html']);
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF4
    public function testPDF4AuditReport(): void
    {
        $this->m153Record('internal_audit', 'M15-AUD', [
            'aud_audit_id' => 'AUD-M15-3',
            'aud_audit_findings' => 'Finding: records retained',
            'aud_finding_classification' => 'minor_nc',
            'aud_audit_scope' => 'ISO 9001',
        ]);

        $rendered = $this->renderTemplate(AuditFindingsReportService::class);
        $this->assertRenderedPdf($rendered);
        $this->assertStringContainsString('AUD-M15-3', $rendered['html']);
        $this->assertStringContainsString('Finding: records retained', $rendered['html']);
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF5
    public function testPDF5CapaReport(): void
    {
        $this->m153Record('corrective_action', 'M15-CA', [
            'ca_reference' => 'CA-M15-3',
            'ca_problem_description' => 'Repeated late approvals',
            'ca_root_cause' => 'Unclear ownership',
            'ca_corrective_action' => 'Assign named approver',
        ]);

        $rendered = $this->renderTemplate(CorrectiveActionTrackerService::class);
        $this->assertRenderedPdf($rendered);
        $this->assertStringContainsString('CA-M15-3', $rendered['html']);
        $this->assertStringContainsString('Repeated late approvals', $rendered['html']);
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF6
    public function testPDF6AspectRegister(): void
    {
        $this->m153Record('environmental_aspects', 'M15-ENV', [
            'env_aspect_name' => 'Water consumption M15.3',
            'env_aspect_activity' => 'Cleaning',
            'env_aspect_aspect_type' => 'water',
            'env_aspect_significant' => '1',
        ]);

        $rendered = $this->renderTemplate(EnvironmentalAspectsReportService::class);
        $this->assertRenderedPdf($rendered);
        $this->assertStringContainsString('Water consumption M15.3', $rendered['html']);
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF7
    public function testPDF7ComplianceReportShared(): void
    {
        $this->m153Record('compliance_evaluation', 'M15-COMP', [
            'compenv_requirement_source' => 'Legal Requirement M15.3',
            'compenv_legal_reference' => 'Regulation 42',
            'compenv_compliance_status' => 'compliant',
        ]);

        // Shared PDF-COMPLIANCE-REPORT template: both M12.6 reports use it.
        $compliance = $this->renderTemplate(ComplianceStatusReportService::class);
        $legal = $this->renderTemplate(LegalComplianceRegisterService::class);

        $this->assertSame('PDF-COMPLIANCE-REPORT', $compliance['template']);
        $this->assertSame('PDF-COMPLIANCE-REPORT', $legal['template']);
        $this->assertRenderedPdf($compliance);
        $this->assertRenderedPdf($legal);
        $this->assertStringContainsString('Legal Requirement M15.3', $compliance['html']);
        $this->assertStringContainsString('Legal Requirement M15.3', $legal['html']);
        $this->assertBrandingAndMetadata($compliance);
    }

    // ---------------------------------------------------------------- PDF8
    public function testPDF8CompletenessReport(): void
    {
        $record = $this->m153Record('planning', 'M15-COMPLETENESS', [
            'plan_quality_objective' => 'Filled objective',
        ]);

        $rendered = $this->renderTemplate(FieldCompletenessReportService::class);
        $this->assertSame('PDF-COMPLETENESS-REPORT', $rendered['template']);
        $this->assertRenderedPdf($rendered);
        $this->assertStringContainsString((string) $record->id, $rendered['html'], 'record id must render');
        $this->assertSame(
            ['module','record_id','common_status','total_fields','filled_fields','missing_fields','completeness_percentage','last_updated'],
            $rendered['payload']['columns']
        );
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF9
    public function testPDF9KpiReport(): void
    {
        IsoContentKpi::create([
            'technical_key' => 'audit_completion_rate',
            'category' => 'audit',
            'name' => ['en' => 'Audit Completion Rate'],
            'description' => ['en' => 'Percentage of planned audits completed on time.'],
            'clause_ref' => '9.2',
            'formula' => '(completed_audits / planned_audits) * 100',
            'unit' => '%',
            'frequency' => 'quarterly',
            'calculation' => 'automatic',
            'thresholds' => ['target' => 100, 'warning' => 85, 'critical' => 70, 'direction' => 'higher_is_better'],
            'roles' => ['owner' => 'quality_manager'],
            'source' => ['type' => 'system', 'table' => 'audits'],
            'version' => 1,
            'is_active' => true,
        ]);
        $this->m153Record('performance_evaluation', 'M15-KPI', [
            'perf_metric_name' => 'Audit Completion Rate',
            'perf_metric_value' => 90,
            'perf_target_value' => 100,
            'perf_metric_unit' => '%',
            'perf_measurement_date' => '2026-01-31',
        ]);

        $rendered = $this->renderTemplate(KpiThresholdReportService::class);
        $this->assertRenderedPdf($rendered);
        $this->assertStringContainsString('Audit Completion Rate', $rendered['html']);
        $this->assertStringContainsString('at_risk', $rendered['html'], 'KPI threshold status must render.');
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF10
    public function testPDF10RiskSummaryReport(): void
    {
        $this->m153Record('planning', 'M15-RS', [
            'plan_quality_objective' => 'Risk summary objective',
            'plan_risk_register' => [
                ['risk_id' => 'R1', 'description' => 'Top risk M15.3', 'likelihood' => 5, 'impact' => 5, 'risk_score' => 25, 'risk_level' => 'critical', 'owner' => 'QA', 'status' => 'open'],
                ['risk_id' => 'R2', 'description' => 'Minor risk', 'likelihood' => 1, 'impact' => 1, 'risk_score' => 1, 'risk_level' => 'low', 'owner' => 'Ops', 'status' => 'open'],
            ],
        ]);

        $rendered = $this->renderTemplate(RiskSummaryReportService::class);
        $this->assertSame('PDF-RISK-SUMMARY-REPORT', $rendered['template']);
        $this->assertRenderedPdf($rendered);
        $this->assertStringContainsString('Top risk M15.3', $rendered['html']);
        $this->assertStringContainsString('Critical', $rendered['html']);
        $this->assertBrandingAndMetadata($rendered);
    }

    // ---------------------------------------------------------------- PDF11
    public function testPDF11SignatureSection(): void
    {
        $record = $this->m153Record('documented_information', 'M15-SIG', ['qms_doc_code' => 'DOC-SIG']);
        $service = app(SignatureService::class);

        $signaturesDir = storage_path('app/m15_3_testing');
        if (!is_dir($signaturesDir)) {
            mkdir($signaturesDir, 0775, true);
        }
        $image = $signaturesDir . '/signature.png';
        file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nH0AAAAASUVORK5CYII='));

        $service->addSignature($record, ['signatory_name' => 'Alice QA', 'signatory_title' => 'Quality Manager', 'signature_date' => '2026-01-16', 'signature_image_path' => $image]);
        $service->addSignature($record, ['signatory_name' => 'Bob Approver', 'signatory_title' => 'Quality Director', 'signature_date' => '2026-01-17']);

        $rendered = $this->renderTemplate(DocumentRegisterReportService::class, function (array $payload) use ($record): array {
            $payload['record'] = $record;

            return $payload;
        });

        $this->assertRenderedPdf($rendered);
        $html = $rendered['html'];
        $this->assertStringContainsString('Signatures', $html);
        $this->assertStringContainsString('Alice QA', $html);
        $this->assertStringContainsString('Quality Manager', $html);
        $this->assertStringContainsString('Bob Approver', $html);
        $this->assertStringContainsString('Quality Director', $html);
        $this->assertStringContainsString('2026-01-16', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html, 'Signature image data URI.');
        $this->assertStringContainsString('__________________________', $html, 'Placeholder for a signatory without an image.');

        @unlink($image);
    }

    // ---------------------------------------------------------------- PDF12
    public function testPDF12MetadataInjection(): void
    {
        // Create a distinct approver without touching any production user.
        User::query()->whereKey(2)->delete();
        $approver = User::forceCreate([
            'id' => 2, 'full_name' => 'Approver Name', 'role_name' => 'quality_manager', 'role_id' => 1,
            'email' => 'm15-3-approver@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time(),
        ]);

        $record = $this->m153Record('documented_information', 'M15-META', ['qms_doc_code' => 'DOC-META'], [
            'common_version' => '3',
            'common_approved_by' => $approver->id,
            'common_approval_date' => '2026-01-15',
            'common_created_by' => 1,
        ]);

        $metadataService = app(PdfMetadataService::class);
        $data = $metadataService->injectMetadata(['custom' => 'kept'], $record);

        $this->assertSame('kept', $data['custom']);
        $this->assertSame('3', $data['document_version'], 'document version');
        $this->assertSame('M15.3 Admin', $data['generated_by'], 'generated user');
        $this->assertSame('Confidential', $data['confidentiality_label'], 'confidentiality label');
        $this->assertSame('Confidential', $data['confidentiality']);
        $this->assertNotNull($data['generated_date'], 'generated date');
        $this->assertSame('Approver Name', $data['approval_metadata']['approver_name']);
        $this->assertSame('2026-01-15', $data['approval_metadata']['approval_date']);
        $this->assertArrayHasKey('signature', $data['approval_metadata'], 'approval metadata includes signature');
        $this->assertArrayHasKey('document_version', $data['labels']);
        $this->assertArrayHasKey('approval', $data['labels']);

        // Footer rendering with injected metadata.
        $rendered = $this->renderTemplate(DocumentRegisterReportService::class, function (array $payload) use ($record): array {
            $payload['record'] = $record;

            return $payload;
        });
        $html = $rendered['footer'];
        $this->assertStringContainsString('Document version', $html);
        $this->assertStringContainsString('3', $html);
        $this->assertStringContainsString('M15.3 Admin', $html);
        $this->assertStringContainsString('Confidential', $html);
        $this->assertStringContainsString('Approver Name', $html);
        $this->assertStringContainsString('2026-01-15', $html);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param class-string $serviceClass
     * @param callable(array<string,mixed>):array<string,mixed>|null $mutate
     * @return array{template:string,html:string,header:string,footer:string,payload:array<string,mixed>,viewData:array<string,mixed>,pdf:string,classes:string[]}
     */
    private function renderTemplate(string $serviceClass, ?callable $mutate = null): array
    {
        $service = app($serviceClass);
        $payload = $service->build($this->admin);
        if ($mutate !== null) {
            $payload = $mutate($payload);
        }

        $template = $service->getPdfTemplateId();
        $viewName = PdfTemplateRegistry::view($template);
        $rendererClass = $service instanceof AdditionalReportService ? AdditionalPdfReportRenderer::class : PdfReportRenderer::class;
        $renderer = app($rendererClass);
        $viewData = $renderer->viewData($payload, $this->admin);

        $html = view('reports.pdf.' . $viewName, $viewData)->render();
        $header = view('reports.pdf.common-header', $viewData)->render();
        $footer = view('reports.pdf.common-footer', $viewData)->render();

        // Render the actual PDF from the same (possibly enriched) payload.
        $pdf = $renderer->render($payload, $this->admin);
        $this->assertFileExists($pdf);

        return [
            'template' => $template,
            'html' => $html . "\n" . $header . "\n" . $footer,
            'header' => $header,
            'footer' => $footer,
            'payload' => $payload,
            'viewData' => $viewData,
            'pdf' => $pdf,
            'classes' => [$serviceClass],
        ];
    }

    /** @param array{pdf:string} $rendered */
    private function assertRenderedPdf(array $rendered): void
    {
        $pdf = $rendered['pdf'];
        $this->assertFileExists($pdf);
        $binary = (string) file_get_contents($pdf);
        $this->assertStringStartsWith('%PDF-', $binary, 'Generated document must be a PDF.');
        $this->assertGreaterThan(500, strlen($binary));
    }

    /** @param array{header:string,footer:string,viewData:array<string,mixed>} $rendered */
    private function assertBrandingAndMetadata(array $rendered): void
    {
        // Branding.
        $this->assertStringContainsString('FlinkISO M15.3 Organisation', $rendered['header']);
        $this->assertStringContainsString('10 Audit Avenue, Athens', $rendered['header']);
        $this->assertStringContainsString('qa-m15-3@example.test', $rendered['header']);
        $this->assertStringContainsString('data:image/png;base64,', $rendered['header'], 'logo in header');
        $this->assertStringContainsString('#0B5FFF', $rendered['header'], 'primary color applied');
        $this->assertStringContainsString('#6C757D', $rendered['footer'], 'secondary color applied');

        // Metadata.
        $this->assertStringContainsString('Confidential', $rendered['footer'], 'confidentiality label');
        $this->assertStringContainsString('M15.3 Admin', $rendered['footer'], 'generated user');
        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}/', $rendered['footer'], 'generated date');
        $this->assertStringContainsString('Document version', $rendered['footer']);
        $this->assertStringContainsString('Catalog version', $rendered['footer']);
    }
}

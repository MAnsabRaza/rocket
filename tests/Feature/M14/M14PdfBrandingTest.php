<?php

namespace Tests\Feature\M14;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoContentKpi;
use App\Models\IsoRecord;
use App\Services\IsoCatalog\BrandingService;
use App\Services\IsoCatalog\PdfMetadataService;
use App\Services\IsoCatalog\SignatureService;
use App\Services\IsoCatalog\Reports\AdditionalReportRegistry;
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
use App\Services\IsoCatalog\Reports\ReportRegistry;
use App\Services\IsoCatalog\Reports\RiskOpportunityReportService;
use App\Services\IsoCatalog\Reports\RiskSummaryReportService;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * M14.3 acceptance tests B1-B6: branding config, metadata injection,
 * signature component, all 10 templates, RTL and backward compatibility.
 */
class M14PdfBrandingTest extends TestCase
{
    use RefreshDatabase;

    private IsoCatalogStandard $standard;
    private IsoCatalogEdition $edition;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (Schema::hasTable('iso_record_signatures')) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            DB::table('iso_record_signatures')->delete();
            DB::table('iso_records')->delete();
            DB::table('iso_content_kpis')->delete();
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);

        $this->standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $this->edition = IsoCatalogEdition::where('standard_id', $this->standard->id)->where('version_year', 2026)->firstOrFail();

        User::whereKey(1)->orWhere('email', 'admin@example.test')->delete();
        $this->admin = User::forceCreate([
            'id' => 1, 'full_name' => 'Admin', 'role_name' => 'admin', 'role_id' => 1,
            'email' => 'admin@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time(),
        ]);

        foreach (['admin_iso_records_export', 'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_import', 'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish'] as $gate) {
            Gate::define($gate, fn ($user) => (int) $user->id === 1);
        }

        config([
            'flinkiso_branding.organization_name' => 'FlinkISO Test Organisation',
            'flinkiso_branding.organization_address' => '100 Quality Street',
            'flinkiso_branding.organization_contact' => 'qa@example.test',
            'flinkiso_branding.logo_path' => '',
            'flinkiso_branding.primary_color' => '#0B5FFF',
            'flinkiso_branding.secondary_color' => '#6C757D',
            'flinkiso_branding.confidentiality_label' => 'Confidential',
        ]);
    }

    /** B1: branding configuration loading. */
    public function testB1BrandingConfiguration(): void
    {
        config([
            'flinkiso_branding.organization_name' => 'Acme ISO',
            'flinkiso_branding.organization_address' => '1 Audit Road',
            'flinkiso_branding.organization_contact' => 'audit@acme.test',
            'flinkiso_branding.primary_color' => '#112233',
            'flinkiso_branding.secondary_color' => '#445566',
            'flinkiso_branding.confidentiality_label' => 'Internal',
        ]);

        $service = app(BrandingService::class);
        $branding = $service->getBranding();

        $this->assertSame('Acme ISO', $branding['organization_name']);
        $this->assertSame('1 Audit Road', $branding['organization_address']);
        $this->assertSame('audit@acme.test', $branding['organization_contact']);
        $this->assertSame('Internal', $branding['confidentiality_label']);
        $this->assertSame(['primary' => '#112233', 'secondary' => '#445566'], $service->getColors());

        $dir = storage_path('app/m14_3_testing');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $logo = $dir . '/logo.png';
        file_put_contents($logo, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nH0AAAAASUVORK5CYII='));

        config(['flinkiso_branding.logo_path' => $logo]);
        $this->assertSame($logo, $service->getLogoPath());
        $this->assertStringStartsWith('data:image/png;base64,', $service->getLogoDataUri());

        @unlink($logo);
        @rmdir($dir);
    }

    /** B2: metadata injection into PDF data. */
    public function testB2MetadataInjection(): void
    {
        $approver = $this->user(2, 'qa_manager', 2, 'approver@example.test', 'Approver Name');
        $record = $this->record('documented_information', 'B2-DOC', [
            'qms_doc_code' => 'DOC-B2',
        ], [
            'common_version' => '3',
            'common_approved_by' => $approver->id,
            'common_approval_date' => '2026-01-15',
        ]);

        app(SignatureService::class)->addSignature($record, [
            'signatory_name' => 'Signer One',
            'signatory_title' => 'Quality Manager',
            'signature_date' => '2026-01-16',
            'signature_image_path' => 'm14_3_testing/signature.png',
        ]);

        $this->actingAs($this->admin);
        $data = app(PdfMetadataService::class)->injectMetadata(['custom' => 'kept'], $record);

        $this->assertSame('kept', $data['custom']);
        $this->assertSame('3', $data['document_version']);
        $this->assertSame('1.0.0', $data['catalog_version']);
        $this->assertSame('Approver Name', $data['approval_metadata']['approver_name']);
        $this->assertSame('2026-01-15', $data['approval_metadata']['approval_date']);
        $this->assertSame('m14_3_testing/signature.png', $data['approval_metadata']['signature']);
        $this->assertInstanceOf(Carbon::class, $data['generated_date']);
        $this->assertSame('Admin', $data['generated_by']);
        $this->assertSame('Confidential', $data['confidentiality_label']);
        $this->assertArrayHasKey('document_version', $data['labels']);
    }

    /** B3: signature section rendering and multiple signatories. */
    public function testB3SignatureSection(): void
    {
        $record = $this->record('internal_audit', 'B3-AUD', ['aud_audit_id' => 'AUD-B3']);
        $service = app(SignatureService::class);

        $dir = storage_path('app/m14_3_testing');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $image = $dir . '/signature.png';
        file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nH0AAAAASUVORK5CYII='));

        $service->addSignature($record, ['signatory_name' => 'Alice Auditor', 'signatory_title' => 'Lead Auditor', 'signature_date' => '2026-02-01', 'signature_image_path' => $image]);
        $service->addSignature($record, ['signatory_name' => 'Bob Approver', 'signatory_title' => 'Quality Director', 'signature_date' => '2026-02-02']);

        $signatures = $service->getSignatures($record);
        $this->assertCount(2, $signatures);
        $this->assertSame('Alice Auditor', $signatures->first()->signatory_name);
        $this->assertSame('Bob Approver', $signatures->last()->signatory_name);
        $this->assertStringStartsWith('data:image/png;base64,', $signatures->first()->signature_image_data_uri);

        $this->actingAs($this->admin);
        $metadata = app(PdfMetadataService::class)->injectReportMetadata([], $record);
        $html = view('reports.pdf._signature', [
            'signatures' => $signatures,
            'rtl' => false,
            'primary_color' => '#0B5FFF',
            'labels' => $metadata['labels'],
        ])->render();

        $this->assertStringContainsString('Signatures', $html);
        $this->assertStringContainsString('Alice Auditor', $html);
        $this->assertStringContainsString('Lead Auditor', $html);
        $this->assertStringContainsString('2026-02-01', $html);
        $this->assertStringContainsString('Bob Approver', $html);
        $this->assertStringContainsString('data:image/png;base64,', $html);

        @unlink($image);
        @rmdir($dir);

        $this->expectException(\InvalidArgumentException::class);
        $service->addSignature($record, ['signatory_name' => '']);
    }

    /** B4: all 10 PDF templates render without error. */
    public function testB4PdfRendering(): void
    {
        $this->seedReportData();

        $services = [
            ComplianceStatusReportService::class,
            LegalComplianceRegisterService::class,
            DocumentRegisterReportService::class,
            RiskOpportunityReportService::class,
            NonconformityLogReportService::class,
            AuditFindingsReportService::class,
            CorrectiveActionTrackerService::class,
            EnvironmentalAspectsReportService::class,
            FieldCompletenessReportService::class,
            KpiThresholdReportService::class,
            RiskSummaryReportService::class,
        ];

        $templates = [];
        foreach ($services as $class) {
            $service = app($class);
            $path = $service->generatePdf($this->admin);
            $this->assertFileExists($path, $class);
            $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path), $class);
            $templates[$service->getPdfTemplateId()] = true;
        }

        $actual = array_keys($templates);
        $expected = PdfTemplateRegistry::ids();
        sort($actual);
        sort($expected);

        $this->assertCount(10, $actual);
        $this->assertSame($expected, $actual);
    }

    /** B5: Arabic PDF renders RTL and the table carries dir="rtl". */
    public function testB5RtlSupport(): void
    {
        $this->record('nonconforming_output', 'B5-NC', ['nc_reference' => 'NC-B5', 'nc_description' => 'Arabic RTL check']);

        app()->setLocale('ar');
        $this->actingAs($this->admin);

        $service = app(NonconformityLogReportService::class);
        $payload = $service->build($this->admin);
        $viewData = app(PdfReportRenderer::class)->viewData($payload, $this->admin);

        $this->assertTrue($viewData['rtl']);
        $this->assertSame('rtl', $payload['direction']);
        $this->assertSame('إصدار المستند', $viewData['labels']['document_version']);

        $html = view('reports.pdf._table', $viewData)->render();
        $this->assertStringContainsString('dir="rtl"', $html);

        $path = $service->generatePdf($this->admin);
        $this->assertFileExists($path);
        $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path));

        $additional = app(FieldCompletenessReportService::class)->generatePdf($this->admin);
        $this->assertFileExists($additional);
        $this->assertStringStartsWith('%PDF-', (string) file_get_contents($additional));

        // Greek metadata keys come from the additive M14 file and must resolve.
        app()->setLocale('el');
        $greekData = app(PdfReportRenderer::class)->viewData($service->build($this->admin), $this->admin);
        $this->assertSame('Έκδοση εγγράφου', $greekData['labels']['document_version']);
        $this->assertSame('ltr', $service->build($this->admin)['direction']);

        app()->setLocale('en');
    }

    /** B6: existing registries/reports/PDFs remain backward compatible. */
    public function testB6BackwardCompatibility(): void
    {
        $this->assertCount(8, ReportRegistry::REPORTS);
        $this->assertCount(7, ReportRegistry::pdfTemplates());
        $this->assertCount(3, AdditionalReportRegistry::REPORTS);
        $this->assertCount(3, AdditionalReportRegistry::pdfTemplates());

        $union = array_unique(array_merge(
            array_keys(ReportRegistry::pdfTemplates()),
            array_keys(AdditionalReportRegistry::pdfTemplates())
        ));
        $expected = PdfTemplateRegistry::ids();
        sort($union);
        sort($expected);
        $this->assertCount(10, $expected);
        $this->assertSame($expected, $union);

        $this->record('compliance_evaluation', 'B6-C', ['compenv_requirement_source' => 'Law B6']);

        $this->actingAs($this->admin);
        $service = app(ComplianceStatusReportService::class);
        $payload = $service->build($this->admin);
        $viewData = app(PdfReportRenderer::class)->viewData($payload, $this->admin);

        $this->assertNotEmpty($viewData['document_version']);
        $this->assertNotEmpty($viewData['catalog_version']);
        $this->assertSame('Confidential', $viewData['confidentiality_label']);
        $this->assertSame('Admin', $viewData['generated_by']);
        $this->assertCount(0, $viewData['signatures']);
        $this->assertNotEmpty($viewData['primary_color']);

        // A configured logo must flow through the branded header without
        // breaking the report that previously rendered without one.
        $dir = storage_path('app/m14_3_testing');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $logo = $dir . '/backward-logo.png';
        file_put_contents($logo, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nH0AAAAASUVORK5CYII='));
        config(['flinkiso_branding.logo_path' => $logo]);

        $path = $service->generatePdf($this->admin);
        $this->assertFileExists($path);
        $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path));

        @unlink($logo);
        @rmdir($dir);

        $index = app(\App\Http\Controllers\IsoCatalog\ReportController::class)->index();
        $this->assertCount(8, $index->getData(true)['reports']);
    }

    private function seedReportData(): void
    {
        $this->record('compliance_evaluation', 'B4-C', ['compenv_requirement_source' => 'Law B4', 'compenv_compliance_status' => 'compliant']);
        $this->record('environmental_aspects', 'B4-E', ['env_aspect_name' => 'Water', 'env_aspect_significant' => '1']);
        $this->record('documented_information', 'B4-D', ['qms_doc_code' => 'DOC-B4', 'qms_doc_title' => 'Procedure']);
        $this->record('planning', 'B4-R', [
            'plan_risk_register' => [['risk_id' => 'R1', 'description' => 'Risk B4', 'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'Owner B4']],
            'plan_quality_objective' => 'Objective B4',
        ]);
        $this->record('nonconforming_output', 'B4-N', ['nc_reference' => 'NC-B4']);
        $this->record('internal_audit', 'B4-A', ['aud_audit_id' => 'AUD-B4']);
        $this->record('corrective_action', 'B4-P', ['ca_reference' => 'CA-B4']);
        $this->record('performance_evaluation', 'B4-K', [
            'perf_metric_name' => 'Audit Completion Rate',
            'perf_metric_value' => 90,
            'perf_target_value' => 100,
            'perf_metric_unit' => '%',
            'perf_measurement_date' => '2026-01-31',
        ]);

        IsoContentKpi::updateOrCreate(['technical_key' => 'audit_completion_rate'], [
            'category' => 'audit',
            'name' => ['en' => 'Audit Completion Rate', 'ar' => 'نسبة إنجاز التدقيقات'],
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
    }

    private function record(string $moduleKey, string $key, array $data, array $attributes = []): IsoRecord
    {
        $module = IsoCatalogModule::where('technical_key', $moduleKey)->firstOrFail();

        $mapped = [];
        foreach (['common_risk_level', 'common_department', 'common_process', 'common_responsible_person', 'common_due_date', 'common_version', 'common_approved_by', 'common_approval_date', 'status', 'common_status'] as $attribute) {
            if (array_key_exists($attribute, $data)) {
                $mapped[$attribute] = $data[$attribute];
                unset($data[$attribute]);
            }
        }

        return IsoRecord::create(array_merge([
            'technical_key' => $key . '-' . uniqid(),
            'module_id' => $module->id,
            'standard_id' => $this->standard->id,
            'edition_id' => $this->edition->id,
            'status' => 'draft',
            'common_status' => 'draft',
            'record_data' => $data,
            'common_created_by' => 1,
            'common_version' => '1',
            'common_created_date' => now(),
        ], $mapped, $attributes));
    }

    private function user(int $id, string $role, int $roleId, string $email, string $name = ''): User
    {
        User::whereKey($id)->orWhere('email', $email)->delete();

        return User::forceCreate([
            'id' => $id, 'full_name' => $name !== '' ? $name : ucfirst($role), 'role_name' => $role,
            'role_id' => $roleId, 'email' => $email, 'password' => 'x',
            'status' => 'active', 'created_at' => time(),
        ]);
    }
}

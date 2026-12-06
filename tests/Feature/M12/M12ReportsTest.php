<?php

namespace Tests\Feature\M12;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\IsoCatalog\Reports\AuditFindingsReportService;
use App\Services\IsoCatalog\Reports\ComplianceStatusReportService;
use App\Services\IsoCatalog\Reports\CorrectiveActionTrackerService;
use App\Services\IsoCatalog\Reports\DocumentRegisterReportService;
use App\Services\IsoCatalog\Reports\EnvironmentalAspectsReportService;
use App\Services\IsoCatalog\Reports\LegalComplianceRegisterService;
use App\Services\IsoCatalog\Reports\NonconformityLogReportService;
use App\Services\IsoCatalog\Reports\ReportRegistry;
use App\Services\IsoCatalog\Reports\RiskOpportunityReportService;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** M12.6 reports R1-R13. */
class M12ReportsTest extends TestCase
{
    use RefreshDatabase;

    private IsoCatalogStandard $standard;
    private IsoCatalogEdition $edition;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Earlier M12.5 tests create reference tables (DDL implicitly commits), so committed
        // record rows can survive their RefreshDatabase rollback. Start every report test clean.
        if (\Illuminate\Support\Facades\Schema::hasTable('iso_records')) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            DB::table('iso_records')->delete();
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        $this->standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $this->edition = IsoCatalogEdition::where('standard_id', $this->standard->id)->where('version_year', 2026)->firstOrFail();
        User::whereKey(1)->orWhere('email', 'admin@example.test')->delete();
        $this->admin = User::forceCreate(['id' => 1, 'full_name' => 'Admin', 'role_name' => 'admin', 'role_id' => 1, 'email' => 'admin@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time()]);
        foreach (['admin_iso_records_export', 'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_import'] as $gate) Gate::define($gate, fn ($user) => (int) $user->id === 1);
    }

    /** R1 Compliance Status Report. */
    public function testR1ComplianceStatusReport(): void
    {
        $service = app(ComplianceStatusReportService::class);
        $this->assertSame('RPT-COMPLIANCE-01', $service->id());
        $this->assertSame(['compenv_requirement_source', 'compenv_legal_reference', 'compenv_compliance_status', 'compenv_evaluation_date', 'compenv_evaluator', 'compenv_noncompliance_action', 'compenv_next_review_date', 'common_status'], $service->getColumns());
        $this->record('compliance_evaluation', 'R1-A', ['compenv_requirement_source' => 'Law A', 'compenv_compliance_status' => 'compliant', 'compenv_evaluation_date' => '2026-01-10']);
        $this->record('compliance_evaluation', 'R1-B', ['compenv_requirement_source' => 'Law B', 'compenv_compliance_status' => 'non_compliant', 'compenv_evaluation_date' => '2026-02-10']);
        $this->assertCount(2, $service->rows($this->admin));
        $filtered = $service->rows($this->admin, ['compliance_status' => 'compliant']);
        $this->assertCount(1, $filtered);
        $this->assertSame('Law A', $filtered[0]['compenv_requirement_source']);
        $this->assertCount(1, $service->rows($this->admin, ['evaluation_date_range' => true, 'date_from' => '2026-02-01']));
        $this->assertArrayNotHasKey('technical_key', $service->rows($this->admin)[0]);
    }

    /** R2 Legal register union of two sections. */
    public function testR2LegalComplianceRegisterUnion(): void
    {
        $service = app(LegalComplianceRegisterService::class);
        $this->assertTrue($service->isUnion());
        $this->assertSame(['compenv_requirement_source', 'compenv_legal_reference', 'env_aspect_legal_requirement', 'env_aspect_name', 'compenv_compliance_status', 'compenv_next_review_date'], $service->getColumns());
        $this->record('compliance_evaluation', 'R2-C', ['compenv_requirement_source' => 'Law A', 'compenv_compliance_status' => 'compliant']);
        $this->record('environmental_aspects', 'R2-E', ['env_aspect_name' => 'Emissions', 'env_aspect_legal_requirement' => 'Permit 1']);
        $rows = $service->rows($this->admin);
        $this->assertCount(2, $rows);
        $this->assertSame('Emissions', collect($rows)->firstWhere('env_aspect_name', 'Emissions')['env_aspect_name']);
        $this->assertCount(1, $service->rows($this->admin, ['compliance_status' => 'compliant']));
    }

    /** R3 Document register, 10 exact columns. */
    public function testR3DocumentRegisterReport(): void
    {
        $service = app(DocumentRegisterReportService::class);
        $this->assertCount(10, $service->getColumns());
        $record = $this->record('documented_information', 'R3-D', ['qms_doc_code' => 'DOC-1', 'qms_doc_title' => 'Procedure', 'qms_doc_type' => 'procedure', 'qms_doc_related_process' => '12']);
        $row = $service->rows($this->admin)[0];
        $this->assertSame('DOC-1', $row['qms_doc_code']);
        $this->assertSame('procedure', $row['qms_doc_type']);
        $this->assertSame('12', $service->documentProcess($record));
        $this->assertCount(1, $service->rows($this->admin, ['type' => 'procedure']));
        $this->assertCount(0, $service->rows($this->admin, ['type' => 'policy']));
    }

    /** R4 Risk report heat map + filter. */
    public function testR4RiskOpportunityReport(): void
    {
        $service = app(RiskOpportunityReportService::class);
        $this->record('planning', 'R4-A', ['common_risk_level' => 'high']);
        $this->record('planning', 'R4-B', ['common_risk_level' => 'high']);
        $this->record('planning', 'R4-C', ['common_risk_level' => 'low']);
        $payload = $service->build($this->admin);
        $this->assertSame(3, $payload['record_count']);
        $this->assertSame(2, $payload['heat_map']['high']);
        $this->assertSame(1, $payload['heat_map']['low']);
        $this->assertCount(2, $service->rows($this->admin, ['risk_level' => 'high']));
    }

    /** R5 Nonconformity log 10 columns + date range. */
    public function testR5NonconformityLog(): void
    {
        $service = app(NonconformityLogReportService::class);
        $this->assertCount(10, $service->getColumns());
        $this->record('nonconforming_output', 'R5-A', ['nc_reference' => 'NC-1', 'nc_detected_date' => '2026-01-05', 'nc_source' => 'internal_audit']);
        $this->record('nonconforming_output', 'R5-B', ['nc_reference' => 'NC-2', 'nc_detected_date' => '2026-03-05', 'nc_source' => 'customer']);
        $this->assertCount(2, $service->rows($this->admin));
        $this->assertCount(1, $service->rows($this->admin, ['detected_date_range' => true, 'date_from' => '2026-02-01']));
        $this->assertCount(1, $service->rows($this->admin, ['source' => 'customer']));
    }

    /** R6 Audit findings 7 columns + process filter. */
    public function testR6AuditFindingsReport(): void
    {
        $service = app(AuditFindingsReportService::class);
        $this->assertCount(7, $service->getColumns());
        $this->record('internal_audit', 'R6-A', ['aud_audit_id' => 'AUD-1', 'aud_audit_date' => '2026-05-01', 'common_process' => '10', 'aud_finding_classification' => 'minor_nc']);
        $this->record('internal_audit', 'R6-B', ['aud_audit_id' => 'AUD-2', 'aud_audit_date' => '2026-06-01', 'common_process' => '20', 'aud_finding_classification' => 'major_nc']);
        $this->assertCount(2, $service->rows($this->admin));
        $this->assertCount(1, $service->rows($this->admin, ['process' => '10']));
        $this->assertCount(1, $service->rows($this->admin, ['finding_type' => 'major_nc']));
        $this->assertCount(1, $service->rows($this->admin, ['audit_date_range' => true, 'date_to' => '2026-05-31']));
    }

    /** R7 CAPA overdue filter, 8 columns. */
    public function testR7CorrectiveActionTracker(): void
    {
        $service = app(CorrectiveActionTrackerService::class);
        $this->assertCount(8, $service->getColumns());
        $this->record('corrective_action', 'R7-A', ['ca_reference' => 'CA-1', 'common_due_date' => now()->subDays(5)->toDateString(), 'common_status' => 'draft']);
        $this->record('corrective_action', 'R7-B', ['ca_reference' => 'CA-2', 'common_due_date' => now()->addDays(10)->toDateString(), 'common_status' => 'draft']);
        $this->assertCount(2, $service->rows($this->admin));
        $overdue = $service->rows($this->admin, ['overdue' => true]);
        $this->assertCount(1, $overdue);
        $this->assertSame('CA-1', $overdue[0]['ca_reference']);
    }

    /** R8 Aspect register significant_only, 10 columns. */
    public function testR8EnvironmentalAspectsReport(): void
    {
        $service = app(EnvironmentalAspectsReportService::class);
        $this->assertCount(10, $service->getColumns());
        $this->record('environmental_aspects', 'R8-A', ['env_aspect_name' => 'Water', 'env_aspect_significant' => '1', 'env_aspect_aspect_type' => 'water', 'env_aspect_impact_severity' => 'high']);
        $this->record('environmental_aspects', 'R8-B', ['env_aspect_name' => 'Noise', 'env_aspect_significant' => '0', 'env_aspect_aspect_type' => 'noise', 'env_aspect_impact_severity' => 'low']);
        $this->assertCount(2, $service->rows($this->admin));
        $this->assertCount(1, $service->rows($this->admin, ['significant_only' => true]));
        $this->assertCount(1, $service->rows($this->admin, ['aspect_type' => 'noise']));
        $this->assertCount(1, $service->rows($this->admin, ['severity' => 'high']));
    }

    /** R9 all 7 PDF templates generate; Arabic RTL. */
    public function testR9PdfGeneration(): void
    {
        $this->record('compliance_evaluation', 'R9-C', ['compenv_requirement_source' => 'Law A']);
        $this->record('environmental_aspects', 'R9-E', ['env_aspect_name' => 'Water']);
        $this->record('documented_information', 'R9-D', ['qms_doc_code' => 'DOC-9']);
        $this->record('planning', 'R9-R', ['plan_risk_register' => [['risk_id' => 'R1', 'likelihood' => 2, 'impact' => 2, 'risk_score' => 4, 'risk_level' => 'low']]]);
        $this->record('nonconforming_output', 'R9-N', ['nc_reference' => 'NC-9']);
        $this->record('internal_audit', 'R9-A', ['aud_audit_id' => 'AUD-9']);
        $this->record('corrective_action', 'R9-P', ['ca_reference' => 'CA-9']);

        $services = [ComplianceStatusReportService::class, LegalComplianceRegisterService::class, DocumentRegisterReportService::class, RiskOpportunityReportService::class, NonconformityLogReportService::class, AuditFindingsReportService::class, CorrectiveActionTrackerService::class, EnvironmentalAspectsReportService::class];
        $pdfIds = [];
        foreach ($services as $class) { $service = app($class); $path = $service->generatePdf($this->admin); $this->assertFileExists($path); $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path)); $pdfIds[$service->getPdfTemplateId()] = true; }
        $this->assertCount(7, $pdfIds, 'Exactly 7 distinct PDF templates.');

        app()->setLocale('ar');
        $arabic = app(NonconformityLogReportService::class)->generatePdf($this->admin);
        $this->assertFileExists($arabic);
        $this->assertStringStartsWith('%PDF-', (string) file_get_contents($arabic));
        $this->assertSame('rtl', app(NonconformityLogReportService::class)->build($this->admin)['direction']);
    }

    /** R10 all 8 reports export XLSX with exact headers. */
    public function testR10XlsxGeneration(): void
    {
        $this->seedAllModules();
        foreach ($this->allServices() as $class) {
            $service = app($class); $path = $service->generateXlsx($this->admin);
            $this->assertFileExists($path);
            $sheet = IOFactory::load($path)->getActiveSheet()->toArray();
            $this->assertSame($service->getColumns(), array_map('strval', $sheet[0]), $service->id());
        }
    }

    /** R11 all 8 reports export CSV with UTF-8 BOM and exact headers. */
    public function testR11CsvGeneration(): void
    {
        $this->seedAllModules();
        foreach ($this->allServices() as $class) {
            $service = app($class); $path = $service->generateCsv($this->admin);
            $this->assertFileExists($path);
            $bytes = (string) file_get_contents($path);
            $this->assertStringStartsWith("\xEF\xBB\xBF", $bytes, $service->id());
            $handle = fopen($path, 'rb'); fgetcsv($handle); fclose($handle);
            $stream = fopen('php://temp', 'w+b'); fwrite($stream, substr($bytes, 3)); rewind($stream); $header = fgetcsv($stream); fclose($stream);
            $this->assertSame($service->getColumns(), $header, $service->id());
        }
    }

    /** R12 en/el/ar render with no raw keys. */
    public function testR12MultiLanguage(): void
    {
        $this->record('compliance_evaluation', 'R12-A', ['compenv_requirement_source' => 'Law A']);
        foreach (['en', 'el', 'ar'] as $locale) {
            app()->setLocale($locale);
            $payload = app(ComplianceStatusReportService::class)->build($this->admin);
            $this->assertNotEmpty($payload['title'], $locale);
            $this->assertStringStartsNotWith('flinkiso.', $payload['title'], $locale);
            $this->assertStringNotContainsString('flinkiso.', $payload['title'], $locale);
            foreach ($payload['column_labels'] as $column => $label) {
                $this->assertNotEmpty($label, $locale . ':' . $column);
                $this->assertStringNotContainsString('flinkiso.', $label, $locale . ':' . $column);
            }
            $this->assertSame($locale === 'ar' ? 'rtl' : 'ltr', $payload['direction'], $locale);
        }
    }

    /** R13 Process Owner scope; Auditor read-only export. */
    public function testR13PermissionScoping(): void
    {
        $owner = $this->user(7, 'process_owner', 4, 'owner@example.test');
        $auditor = $this->user(8, 'auditor', 3, 'auditor@example.test');
        Gate::define('admin_iso_records_export', fn ($user) => in_array((int) $user->id, [1, 7, 8], true));
        Gate::define('admin_iso_records_list', fn () => true);
        Gate::define('admin_iso_records_manage', fn ($user) => (int) $user->id === 1);
        Gate::define('admin_iso_records_submit', fn ($user) => in_array((int) $user->id, [1, 7], true));
        Gate::define('admin_iso_records_review', fn ($user) => (int) $user->id === 1);
        Gate::define('admin_iso_records_approve', fn ($user) => (int) $user->id === 1);
        Gate::define('admin_iso_records_publish', fn ($user) => (int) $user->id === 1);
        DB::table('iso_record_scope_assignments')->insert(['user_id' => 7, 'scope_type' => 'department', 'scope_ref' => '1', 'created_at' => now(), 'updated_at' => now()]);

        $this->record('compliance_evaluation', 'R13-OWN', ['common_department' => '1', 'compenv_requirement_source' => 'Mine']);
        $this->record('compliance_evaluation', 'R13-OTHER', ['common_department' => '2', 'compenv_requirement_source' => 'Other']);
        $service = app(ComplianceStatusReportService::class);

        $this->assertCount(2, $service->rows($this->admin));
        $ownerRows = $service->rows($owner);
        $this->assertCount(1, $ownerRows);
        $this->assertSame('Mine', $ownerRows[0]['compenv_requirement_source']);
        // Auditor can export all but has no manage/edit permission.
        $this->assertCount(2, $service->rows($auditor));
        $this->assertFalse(Gate::forUser($auditor)->allows('admin_iso_records_manage'));

        $denied = $this->user(9, 'process_owner', 4, 'denied@example.test');
        Gate::define('admin_iso_records_export', fn ($user) => (int) $user->id !== 9);
        $this->expectException(\DomainException::class);
        $service->rows($denied);
    }

    /** Routes/controller: exactly 8 reports are exposed. */
    public function testReportRoutesAreRegistered(): void
    {
        $matched = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/iso-catalog/reports'));
        $this->assertSame('iso-catalog/reports', $matched->uri());
        $this->assertSame(\App\Http\Controllers\IsoCatalog\ReportController::class . '@index', $matched->getActionName());
        $this->assertContains('can:admin_iso_records_export', $matched->gatherMiddleware());
        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/iso-catalog/reports/RPT-NC-01/export/' . $format));
            $this->assertSame('iso-catalog/reports/{reportId}/export/' . $format, $route->uri());
        }
        // Controller contract (HTTP middleware is ionCube-encoded in this runtime).
        $this->actingAs($this->admin);
        $index = app(\App\Http\Controllers\IsoCatalog\ReportController::class)->index();
        $this->assertCount(8, $index->getData(true)['reports']);
        $request = \Illuminate\Http\Request::create('/iso-catalog/reports/RPT-NC-01');
        $request->setUserResolver(fn () => $this->admin);
        $show = app(\App\Http\Controllers\IsoCatalog\ReportController::class)->show('RPT-NC-01', $request);
        $this->assertSame('RPT-NC-01', $show->getData(true)['report_id']);
    }

    /** @return array<int, string> */
    private function allServices(): array
    {
        return [ComplianceStatusReportService::class, LegalComplianceRegisterService::class, DocumentRegisterReportService::class, RiskOpportunityReportService::class, NonconformityLogReportService::class, AuditFindingsReportService::class, CorrectiveActionTrackerService::class, EnvironmentalAspectsReportService::class];
    }

    private function seedAllModules(): void
    {
        $this->record('compliance_evaluation', 'RS-C', ['compenv_requirement_source' => 'Law A']);
        $this->record('environmental_aspects', 'RS-E', ['env_aspect_name' => 'Water']);
        $this->record('documented_information', 'RS-D', ['qms_doc_code' => 'DOC-1']);
        $this->record('planning', 'RS-R', ['common_risk_level' => 'high']);
        $this->record('nonconforming_output', 'RS-N', ['nc_reference' => 'NC-1']);
        $this->record('internal_audit', 'RS-A', ['aud_audit_id' => 'AUD-1']);
        $this->record('corrective_action', 'RS-P', ['ca_reference' => 'CA-1']);
    }

    private function record(string $moduleKey, string $key, array $data): Record
    {
        $module = IsoCatalogModule::where('technical_key', $moduleKey)->firstOrFail();
        foreach (['common_risk_level', 'common_department', 'common_process', 'common_responsible_person', 'common_due_date', 'common_version'] as $attribute) {
            if (array_key_exists($attribute, $data)) { $value = $data[$attribute]; unset($data[$attribute]); $attributes[$attribute] = $value; }
        }
        $attributes = $attributes ?? [];
        return Record::create(array_merge([
            'technical_key' => $key . '-' . uniqid(), 'module_id' => $module->id, 'standard_id' => $this->standard->id,
            'edition_id' => $this->edition->id, 'status' => 'draft', 'common_status' => 'draft',
            'record_data' => $data, 'common_created_by' => 1, 'common_version' => '1', 'common_created_date' => now(),
        ], $attributes));
    }

    private function user(int $id, string $role, int $roleId, string $email): User
    {
        User::whereKey($id)->orWhere('email', $email)->delete();
        return User::forceCreate(['id' => $id, 'full_name' => ucfirst($role), 'role_name' => $role, 'role_id' => $roleId, 'email' => $email, 'password' => 'x', 'status' => 'active', 'created_at' => time()]);
    }
}

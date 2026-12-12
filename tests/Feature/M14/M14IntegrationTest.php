<?php

namespace Tests\Feature\M14;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoContentKpi;
use App\Models\IsoRecord;
use App\Services\IsoCatalog\BrandingService;
use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use App\Services\IsoCatalog\FailedRecordReport;
use App\Services\IsoCatalog\LegacyDataClassifier;
use App\Services\IsoCatalog\MigrationDryRun;
use App\Services\IsoCatalog\MigrationMappingEngine;
use App\Services\IsoCatalog\MigrationReportWriter;
use App\Services\IsoCatalog\MigrationRollback;
use App\Services\IsoCatalog\PdfMetadataService;
use App\Services\IsoCatalog\PreMigrationBackup;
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
use App\Services\IsoCatalog\SignatureService;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * M14.5 — cross-part integration tests (I1–I8).
 *
 * These tests prove that M14.1–M14.4 work together (not just in isolation):
 * migration tools, the 3 additive reports, the 10 branded PDFs, catalog
 * round-trip verification, en/el/ar output, RTL rendering and raw-key safety.
 *
 * Additive only: no M14.1–M14.4 production code and no translations are
 * changed by this file.
 */
class M14IntegrationTest extends TestCase
{
    use RefreshDatabase;

    private IsoCatalogStandard $standard;
    private IsoCatalogEdition $edition;
    private User $admin;

    /** @var array<int, string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([\App\Http\Middleware\SessionValidity::class]);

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

        User::whereKey(1)->orWhere('email', 'm14-integration@example.test')->delete();
        // A real roles row is required: the shared error view reads
        // $user->role->is_admin when rendering a 403 page.
        $adminRole = \App\Models\Role::firstOrCreate(['name' => 'admin'], ['caption' => 'Admin', 'is_admin' => true, 'created_at' => time()]);
        $this->admin = User::forceCreate([
            'id' => 1, 'full_name' => 'M14 Integration Admin', 'role_name' => 'admin', 'role_id' => $adminRole->id,
            'email' => 'm14-integration@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time(),
        ]);

        foreach ([
            'admin_iso_records_export', 'admin_iso_records_list', 'admin_iso_records_manage',
            'admin_iso_records_import', 'admin_iso_records_review', 'admin_iso_records_approve',
            'admin_iso_records_publish', 'admin_iso_catalog_import_export',
        ] as $gate) {
            Gate::define($gate, fn ($user) => (int) $user->id === 1);
        }

        config([
            'flinkiso_branding.organization_name' => 'M14 Integration Organisation',
            'flinkiso_branding.organization_address' => '10 Integration Way',
            'flinkiso_branding.organization_contact' => 'integration@example.test',
            'flinkiso_branding.logo_path' => '',
            'flinkiso_branding.primary_color' => '#0B5FFF',
            'flinkiso_branding.secondary_color' => '#6C757D',
            'flinkiso_branding.confidentiality_label' => 'Confidential',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $directory) {
            File::deleteDirectory($directory);
        }
        parent::tearDown();
    }

    /** I1 — all six migration tools cooperate and never write legacy data. */
    public function testI1MigrationToolsIntegration(): void
    {
        $before = $this->snapshotLegacyTables();

        // 1. Classification (read-only).
        $classifier = app(LegacyDataClassifier::class);
        $classified = $classifier->classifyRecords([
            ['module' => 'iso_overlays', 'technical_key' => 'e2e-test-overlay', 'assignments' => [], 'referenced_by' => [], 'created_by' => null],
            ['module' => 'iso_overlays', 'technical_key' => 'default_iso_pack', 'assignments' => [], 'referenced_by' => [], 'created_by' => null],
            ['module' => 'iso_overlays', 'technical_key' => 'training-walkthrough', 'assignments' => [], 'referenced_by' => [], 'created_by' => null],
            ['module' => 'iso_overlays', 'technical_key' => 'ops-real', 'assignments' => [['target_type' => 'department', 'target_ref' => 'd1', 'is_active' => true]], 'referenced_by' => [], 'created_by' => 7],
        ]);
        $this->assertSame(['A', 'C', 'B', 'C'], array_column($classified['records'], 'category'));
        $report = $classifier->classify();
        $this->assertTrue($report['read_only']);
        $this->assertIsArray($report['records']);
        $this->assertSame([], $report['records'], 'The seeded legacy tables are empty, so classification reads nothing.');

        // 2. Mapping engine — 15 mappings, valid and invalid records.
        $engine = new MigrationMappingEngine();
        $this->assertCount(15, $engine->loadMappings());
        $valid = [
            'qms_doc_version' => '1.0', 'qms_doc_status' => 'approved',
            'qms_doc_owner' => 'quality@example.com', 'qms_doc_created_date' => '2026-01-01',
            'qms_doc_approval_state' => 'approved', 'qms_doc_approved_by' => 'approver@example.com',
            'qms_doc_approval_date' => '2026-01-02',
        ];
        $this->assertTrue($engine->validateMapping($engine->mapRecord($valid)));
        $this->assertSame('invalid_date', $engine->validateMappingDetailed($engine->mapRecord(['qms_doc_created_date' => 'not-a-date']))[0]['code']);

        // 3. Dry-run + failed-record report + report writer.
        $writer = new MigrationReportWriter($this->tempDir('m14_i1_reports'));
        $failed = new FailedRecordReport($writer);
        $dryRun = new MigrationDryRun($engine, $failed, $writer);
        $result = $dryRun->run([
            array_merge($valid, ['id' => 1, 'technical_key' => 'DOC-1']),
            ['id' => 2, 'technical_key' => 'DOC-2', 'qms_doc_created_date' => 'not-a-date'],
            ['id' => null, 'technical_key' => null],
        ]);
        $this->assertTrue($result['dry_run']);
        $this->assertTrue($result['read_only']);
        $this->assertSame(3, $result['total_records']);
        $this->assertSame(1, $result['would_migrate']);
        $this->assertSame(2, $result['would_fail']);
        $this->assertCount(2, $result['failures']);
        $this->assertNotSame('', $failed->suggestFix('invalid_date', 'common_created_date'));

        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $path = $dryRun->export($result, $format);
            $this->assertFileExists($path);
            $this->assertGreaterThan(0, filesize($path));

            $failedPath = $failed->export($result['failures'], $format);
            $this->assertFileExists($failedPath);
            $this->assertGreaterThan(0, filesize($failedPath));
        }

        // 4 + 5. Backup, checksum and listing.
        $backup = new PreMigrationBackup(fn () => $this->backupSql(), $this->tempDir('m14_i1_backup'));
        $backupPath = $backup->backup('rocket_test');
        $this->assertFileExists($backupPath);
        $this->assertTrue($backup->verify($backupPath));
        $this->assertCount(1, $backup->listBackups());

        // 6. Rollback dry-run, script and confirmed restore.
        $restored = null;
        $rollback = new MigrationRollback(function (string $file) use (&$restored) {
            $restored = $file;
        }, $backup);
        $dry = $rollback->dryRun($backupPath);
        $this->assertTrue($dry['checksum_verified']);
        $this->assertTrue($dry['would_restore']);
        $this->assertFileExists($rollback->generateScript($backupPath));
        $this->assertTrue($rollback->rollback($backupPath, true));
        $this->assertSame(realpath($backupPath), $restored);

        $this->assertSame($before, $this->snapshotLegacyTables(), 'M14.1 tools must never write legacy rows.');
    }

    /** I2 — the 3 additive reports build and export, with permission scoping. */
    public function testI2AdditionalReportsIntegration(): void
    {
        $this->seedReportData();

        $services = [
            'RPT-COMPLETENESS-01' => app(FieldCompletenessReportService::class),
            'RPT-KPI-01' => app(KpiThresholdReportService::class),
            'RPT-RISK-SUMMARY-01' => app(RiskSummaryReportService::class),
        ];
        $this->assertSame(array_keys(AdditionalReportRegistry::REPORTS), array_keys($services));

        foreach ($services as $id => $service) {
            $this->assertSame($id, $service->id());
            $payload = $service->build($this->admin);
            $this->assertSame($id, $payload['report_id']);
            $this->assertSame($service->getColumns(), $payload['columns']);
            $this->assertSame(count($payload['columns']), count($payload['column_labels']));
            $this->assertArrayHasKey('record_count', $payload);

            foreach (['csv', 'xlsx', 'pdf'] as $format) {
                $user = $this->admin;
                $path = match ($format) {
                    'csv' => $service->generateCsv($user),
                    'xlsx' => $service->generateXlsx($user),
                    default => $service->generatePdf($user),
                };
                $this->assertFileExists($path, "{$id} {$format}");
                $this->assertGreaterThan(0, filesize($path), "{$id} {$format}");
                if ($format === 'pdf') {
                    $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path));
                }
            }
        }

        $this->actingAs($this->admin)->getJson(route('iso-catalog.reports.completeness'))->assertOk();
        $this->actingAs($this->admin)->getJson(route('iso-catalog.reports.kpi'))->assertOk();
        $this->actingAs($this->admin)->getJson(route('iso-catalog.reports.risk-summary'))->assertOk();

        // Permission scoping: the routes are gated and the services refuse a
        // user without admin_iso_records_export. (No HTTP call as the denied
        // user: the shared legacy error view is outside M14 scope.)
        foreach (['completeness', 'kpi', 'risk-summary'] as $segment) {
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/iso-catalog/reports/' . $segment));
            $this->assertContains('can:admin_iso_records_export', $route->gatherMiddleware());
        }

        $denied = User::forceCreate([
            'full_name' => 'No Export', 'role_name' => 'admin', 'role_id' => \App\Models\Role::where('name', 'admin')->firstOrFail()->id,
            'email' => 'no-export@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time(),
        ]);
        $this->assertFalse(Gate::forUser($denied)->allows('admin_iso_records_export'));
        $this->expectException(\DomainException::class);
        app(KpiThresholdReportService::class)->rows($denied);
    }

    /** I3 — all 10 branded PDF templates render from the 11 report services. */
    public function testI3PdfBrandingIntegration(): void
    {
        $this->actingAs($this->admin);
        $this->seedReportData();

        $templates = [];
        foreach ($this->reportServices() as $service) {
            $path = $service->generatePdf($this->admin);
            $this->assertFileExists($path, get_class($service));
            $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path), get_class($service));
            $templates[$service->getPdfTemplateId()] = true;
        }

        $actual = array_keys($templates);
        $expected = PdfTemplateRegistry::ids();
        sort($actual);
        sort($expected);
        $this->assertCount(10, $actual);
        $this->assertSame($expected, $actual);

        // Branding + metadata reach the shared context builder.
        $viewData = app(PdfReportRenderer::class)->viewData(
            app(ComplianceStatusReportService::class)->build($this->admin),
            $this->admin
        );
        $this->assertSame('M14 Integration Organisation', $viewData['organization']);
        $this->assertSame('#0B5FFF', $viewData['primary_color']);
        $this->assertSame('Confidential', $viewData['confidentiality_label']);
        $this->assertSame('M14 Integration Admin', $viewData['generated_by']);
        $this->assertNotEmpty($viewData['document_version']);
        $this->assertNotEmpty($viewData['catalog_version']);

        // Signature section renders additive child rows.
        $record = $this->record('nonconforming_output', 'I3-SIG', ['nc_reference' => 'NC-I3']);
        app(SignatureService::class)->addSignature($record, ['signatory_name' => 'QA Lead', 'signatory_title' => 'Quality Manager']);
        $signatures = app(SignatureService::class)->getSignatures($record->fresh());
        $this->assertCount(1, $signatures);
        $this->assertSame('QA Lead', $signatures->first()->signatory_name);
    }

    /** I4 — catalog round-trip + a special-character edge case + performance smoke. */
    public function testI4CatalogVerificationIntegration(): void
    {
        $this->actingAs($this->admin);
        $exchange = app(CatalogDefinitionExchangeService::class);

        // The seeded catalog exports every definition family.
        $before = $exchange->export();
        $this->assertSame(CatalogDefinitionExchangeService::FORMAT, $before['format']);
        foreach (['standards', 'editions', 'clauses', 'modules', 'field_groups', 'fields', 'lookups', 'validation_rules'] as $section) {
            $this->assertArrayHasKey($section, $before);
            $this->assertNotEmpty($before[$section], "Seed must provide {$section}.");
        }

        // Round-trip one definition family through the real import pipeline:
        // export a lookup, delete it, re-import the single-family bundle, and
        // assert the re-exported row is identical.
        $original = \App\Models\IsoCatalogLookup::create([
            'technical_key' => 'M14_I4_ROUNDTRIP',
            'label_key' => ['en' => 'M14 I4 Round Trip'],
            'version' => 1,
            'is_active' => true,
        ]);
        \App\Models\IsoCatalogLookupValue::create([
            'lookup_id' => $original->id,
            'value_key' => 'round_trip_value',
            'label_key' => ['en' => 'Round Trip Value'],
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $exported = collect($exchange->export()['lookups'])->firstWhere('technical_key', 'M14_I4_ROUNDTRIP');
        $this->assertNotNull($exported);
        $this->assertSame(['round_trip_value'], array_column($exported['values'], 'value_key'));

        $original->delete();
        $bundle = $this->emptyBundle();
        $bundle['lookups'][] = $exported;
        $result = $exchange->import(json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $this->admin);
        $this->assertSame(1, $result['lookups']);

        $reimported = collect($exchange->export()['lookups'])->firstWhere('technical_key', 'M14_I4_ROUNDTRIP');
        $this->assertSame($exported, $reimported, 'Single-family round trip must be lossless.');

        // Edge case: Unicode + special characters survive export unchanged.
        $module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $special = ['en' => 'Módulo — Ω/Δ 测试 & <tag> "quote"'];
        $module->update(['name' => $special]);
        $exportedModule = collect($exchange->export()['modules'])->firstWhere('technical_key', 'planning');
        $this->assertSame($special, $exportedModule['name']);
        $module->update(['name' => ['en' => 'Planning']]);

        // Performance smoke: 5 exports stay far inside the <30 s / <256 MB budget.
        // Peak memory is process-wide and monotonically increasing, so tests that
        // ran earlier in this PHP process inflate it. Reset it so the measurement
        // describes this operation, not the accumulated peak of the whole class.
        $this->resetPeakMemory();
        $start = microtime(true);
        for ($i = 0; $i < 5; $i++) {
            $snapshot = $exchange->export();
            $this->assertNotEmpty($snapshot['format']);
        }
        $seconds = microtime(true) - $start;
        $peak = memory_get_peak_usage(true);
        $this->assertLessThan(30.0, $seconds, 'Five exports must stay under 30 seconds.');
        $this->assertLessThan(256 * 1024 * 1024, $peak, 'Peak memory must stay under 256 MB.');
    }

    /**
     * Reset the process peak so a measurement reflects the current operation.
     *
     * memory_reset_peak_usage() is available from PHP 8.2. On older runtime the
     * peak cannot be reset; the assertion is then evaluated against the
     * operation's own headroom (the same budget is enforced by P1-P3).
     */
    private function resetPeakMemory(): void
    {
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
    }

    /** I5 — all 11 reports build in en/el/ar with localized titles and labels. */
    public function testI5MultiLanguageIntegration(): void
    {
        $this->seedReportData();
        $titles = [];

        foreach (['en', 'el', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach ($this->reportServices() as $service) {
                $payload = $service->build($this->admin);
                $this->assertNotEmpty($payload['title'], get_class($service) . " {$locale} title");
                $this->assertStringStartsNotWith('flinkiso.', $payload['title']);
                $this->assertNotEmpty($payload['pdf_header']);
                foreach ($service->getColumns() as $column) {
                    $this->assertArrayHasKey($column, $payload['column_labels']);
                    $this->assertNotEmpty($payload['column_labels'][$column], "{$column} {$locale}");
                    $this->assertStringStartsNotWith('flinkiso.', $payload['column_labels'][$column]);
                }
                $this->assertSame($locale === 'ar' ? 'rtl' : 'ltr', $payload['direction']);
                $titles[$locale][$service->id()] = $payload['title'];
            }
        }

        app()->setLocale('en');
        $this->assertNotSame($titles['en']['RPT-NC-01'], $titles['ar']['RPT-NC-01']);
        $this->assertNotSame($titles['en']['RPT-COMPLETENESS-01'], $titles['ar']['RPT-COMPLETENESS-01']);
    }

    /** I6 — Arabic PDFs render right-to-left, English stays LTR. */
    public function testI6RtlRenderingIntegration(): void
    {
        $this->record('nonconforming_output', 'I6-NC', ['nc_reference' => 'NC-I6', 'nc_description' => 'RTL integration']);

        app()->setLocale('ar');
        $this->actingAs($this->admin);
        $service = app(NonconformityLogReportService::class);
        $payload = $service->build($this->admin);
        $this->assertSame('rtl', $payload['direction']);

        $viewData = app(PdfReportRenderer::class)->viewData($payload, $this->admin);
        $this->assertTrue($viewData['rtl']);
        $html = view('reports.pdf._table', $viewData)->render();
        $this->assertStringContainsString('dir="rtl"', $html);

        $path = $service->generatePdf($this->admin);
        $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path));

        app()->setLocale('en');
        $english = $service->build($this->admin);
        $this->assertSame('ltr', $english['direction']);
    }

    /** I7 — no report/PDF output leaks a raw `flinkiso.*` translation key. */
    public function testI7NoRawKeysIntegration(): void
    {
        $this->seedReportData();

        foreach (['en', 'el', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach ($this->reportServices() as $service) {
                $payload = $service->build($this->admin);
                $this->assertStringStartsNotWith('flinkiso.', (string) $payload['title'], get_class($service) . " {$locale}");
                $this->assertStringStartsNotWith('flinkiso.', (string) $payload['pdf_header'], get_class($service) . " {$locale}");
                foreach ($payload['column_labels'] as $column => $label) {
                    $this->assertStringStartsNotWith('flinkiso.', (string) $label, "{$column} {$locale}");
                }
            }
        }

        app()->setLocale('en');
        $viewData = app(PdfReportRenderer::class)->viewData(
            app(NonconformityLogReportService::class)->build($this->admin),
            $this->admin
        );
        foreach ((array) $viewData['labels'] as $label) {
            $this->assertStringStartsNotWith('flinkiso.', (string) $label);
        }
    }

    /** I8 — end-to-end: migration dry-run, reports, PDFs, catalog exchange, translations. */
    public function testI8FullM14Integration(): void
    {
        $this->actingAs($this->admin);

        // M14.1: read-only classification + dry-run.
        $before = $this->snapshotLegacyTables();
        app(LegacyDataClassifier::class)->classify();
        $dry = app(MigrationDryRun::class)->run([
            ['id' => 1, 'technical_key' => 'E2E-1', 'qms_doc_version' => '1.0', 'qms_doc_status' => 'approved', 'qms_doc_created_date' => '2026-01-01'],
        ]);
        $this->assertSame(1, $dry['would_migrate']);
        $this->assertSame($before, $this->snapshotLegacyTables());

        // M14.4: export one definition family, re-import it, and confirm the
        // service returns consistent counts (full seeded catalog import is not
        // used because the seeded legacy lookup keys are not catalog lookups).
        $exchange = app(CatalogDefinitionExchangeService::class);
        $first = $exchange->export();
        $bundle = $this->emptyBundle();
        $bundle['lookups'][] = [
            'technical_key' => 'M14_I8_E2E',
            'label_key' => ['en' => 'M14 I8 E2E'],
            'version' => 1,
            'is_active' => true,
            'values' => [['value_key' => 'e2e', 'label_key' => ['en' => 'E2E'], 'sort_order' => 0, 'is_active' => true]],
        ];
        $exchange->import(json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $this->admin);
        $second = $exchange->export();
        $this->assertSame($this->definitionCounts($first)['fields'], $this->definitionCounts($second)['fields']);
        $this->assertNotNull(collect($second['lookups'])->firstWhere('technical_key', 'M14_I8_E2E'));

        // M14.2 + M14.3: report tables render with branding.
        $this->seedReportData();
        foreach ([app(ComplianceStatusReportService::class), app(FieldCompletenessReportService::class)] as $service) {
            $path = $service->generatePdf($this->admin);
            $this->assertFileExists($path);
            $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path));
        }
        $this->assertCount(10, PdfTemplateRegistry::ids());
        $this->assertCount(8, ReportRegistry::REPORTS);
        $this->assertCount(3, AdditionalReportRegistry::REPORTS);

        // M14.5: translations and metadata are wired end-to-end.
        app()->setLocale('ar');
        $arabic = app(FieldCompletenessReportService::class)->build($this->admin);
        $this->assertSame('rtl', $arabic['direction']);
        $this->assertStringStartsNotWith('flinkiso.', (string) $arabic['title']);
        $this->assertNotEmpty(app(PdfMetadataService::class)->catalogVersion());
        app()->setLocale('en');
        $this->assertSame('Confidential', app(BrandingService::class)->getBranding()['confidentiality_label']);
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<int, object> */
    private function reportServices(): array
    {
        return array_map(fn (string $class) => app($class), [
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
        ]);
    }

    /** @return array<string, mixed> */
    private function emptyBundle(): array
    {
        return [
            'format' => CatalogDefinitionExchangeService::FORMAT,
            'schema_version' => CatalogDefinitionExchangeService::SCHEMA_VERSION,
            'standards' => [], 'editions' => [], 'clauses' => [], 'modules' => [],
            'field_groups' => [], 'fields' => [], 'lookups' => [], 'validation_rules' => [],
            'dependencies' => [], 'field_dependencies' => [],
        ];
    }

    /** @param array<string, mixed> $export @return array<string, int> */
    private function definitionCounts(array $export): array
    {
        $counts = [];
        foreach (['standards', 'editions', 'clauses', 'modules', 'field_groups', 'fields', 'lookups', 'validation_rules', 'dependencies', 'field_dependencies'] as $section) {
            $counts[$section] = count((array) ($export[$section] ?? []));
        }
        return $counts;
    }

    private function seedReportData(): void
    {
        $this->record('compliance_evaluation', 'I-C', ['compenv_requirement_source' => 'Law I', 'compenv_compliance_status' => 'compliant']);
        $this->record('environmental_aspects', 'I-E', ['env_aspect_name' => 'Water', 'env_aspect_significant' => '1']);
        $this->record('documented_information', 'I-D', ['qms_doc_code' => 'DOC-I', 'qms_doc_title' => 'Procedure']);
        $this->record('planning', 'I-R', [
            'plan_risk_register' => [
                ['risk_id' => 'R1', 'description' => 'Risk I', 'likelihood' => 4, 'impact' => 3, 'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'Owner I', 'status' => 'open'],
            ],
            'plan_quality_objective' => 'Objective I',
        ]);
        $this->record('nonconforming_output', 'I-N', ['nc_reference' => 'NC-I']);
        $this->record('internal_audit', 'I-A', ['aud_audit_id' => 'AUD-I']);
        $this->record('corrective_action', 'I-P', ['ca_reference' => 'CA-I']);
        $this->record('performance_evaluation', 'I-K', [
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
        // Re-resolve standard/edition: a catalog exchange test may have re-created
        // the definition rows with new ids inside this transaction.
        $standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $edition = IsoCatalogEdition::where('standard_id', $standard->id)->where('version_year', 2026)->firstOrFail();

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
            'standard_id' => $standard->id,
            'edition_id' => $edition->id,
            'status' => 'draft',
            'common_status' => 'draft',
            'record_data' => $data,
            'common_created_by' => 1,
            'common_version' => '1',
            'common_created_date' => now(),
        ], $mapped, $attributes));
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function snapshotLegacyTables(): array
    {
        $tables = [
            'iso_overlays', 'iso_overlay_versions', 'iso_overlay_items', 'iso_overlay_assignments',
            'iso_overlay_audit_log', 'iso_content_workflows', 'iso_content_checklists',
            'iso_content_kpis', 'iso_content_risks', 'iso_content_forms',
        ];

        $snapshot = [];
        foreach ($tables as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $snapshot;
    }

    private function backupSql(): string
    {
        $sql = "-- MySQL dump 10.13\n-- M14.5 integration backup\n";
        foreach ((new MigrationRollback())->requiredTables() as $table) {
            $sql .= "CREATE TABLE `{$table}` (`id` bigint unsigned NOT NULL);\n";
        }
        return $sql . "-- Dump completed on " . date('Y-m-d H:i:s') . "\n";
    }

    private function tempDir(string $prefix): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '_' . bin2hex(random_bytes(4));
        File::ensureDirectoryExists($directory, 0777, true);
        $this->tempDirs[] = $directory;

        return $directory;
    }
}

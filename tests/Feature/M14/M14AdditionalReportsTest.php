<?php

namespace Tests\Feature\M14;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoContentKpi;
use App\Services\IsoCatalog\Reports\AdditionalReportService;
use App\Services\IsoCatalog\Reports\FieldCompletenessReportService;
use App\Services\IsoCatalog\Reports\KpiThresholdReportService;
use App\Services\IsoCatalog\Reports\RiskSummaryReportService;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * M14.2 acceptance tests R1-R8: 3 additive reports, exact columns, filters,
 * PDF/XLSX/CSV, en/el/ar, and permission scoping.
 *
 * Runs on the local test database (rocket_test). Production is never used.
 */
class M14AdditionalReportsTest extends TestCase
{
    use RefreshDatabase;

    private IsoCatalogStandard $standard;
    private IsoCatalogEdition $edition;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (\Illuminate\Support\Facades\Schema::hasTable('iso_records')) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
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
    }

    /** R1: Field Completeness — exact columns, filters and real completeness math. */
    public function testR1FieldCompletenessReport(): void
    {
        $service = app(FieldCompletenessReportService::class);
        $this->assertInstanceOf(AdditionalReportService::class, $service);
        $this->assertSame('RPT-COMPLETENESS-01', $service->id());
        $this->assertSame([
            'module', 'record_id', 'common_status', 'total_fields', 'filled_fields',
            'missing_fields', 'completeness_percentage', 'last_updated',
        ], $service->getColumns());

        $record = $this->record('planning', 'COMP-1', [
            'plan_risk_register' => [['risk_id' => 'R1', 'risk_score' => 4, 'risk_level' => 'low']],
            'plan_quality_objective' => 'Improve delivery',
        ]);

        $rows = $service->rows($this->admin);
        $this->assertCount(1, $rows);
        $row = $rows[0];

        $expectedTotal = IsoCatalogField::where('status', '!=', 'retired')
            ->where(function ($query) {
                $query->where('module_key', 'planning')->orWhere('module_key', 'ALL');
            })->count();

        $this->assertSame('planning', $row['module']);
        $this->assertSame($record->id, $row['record_id']);
        $this->assertSame('draft', $row['common_status']);
        $this->assertSame($expectedTotal, $row['total_fields']);
        $this->assertSame(2, $row['filled_fields']);
        $this->assertSame($expectedTotal - 2, $row['missing_fields']);
        $this->assertSame(round((2 / $expectedTotal) * 100, 2), $row['completeness_percentage']);
        $this->assertNotNull($row['last_updated']);
        $this->assertArrayNotHasKey('technical_key', $row);

        $this->assertCount(1, $service->rows($this->admin, ['module' => 'planning']));
        $this->assertCount(0, $service->rows($this->admin, ['module' => 'internal_audit']));
        $this->assertCount(1, $service->rows($this->admin, ['status' => 'draft']));
        $this->assertCount(0, $service->rows($this->admin, ['status' => 'archived']));
        $this->assertCount(0, $service->rows($this->admin, ['completeness_threshold' => 0]));
        $this->assertCount(1, $service->rows($this->admin, ['completeness_threshold' => 101]));
    }

    /** R2: KPI and Threshold — exact columns, variance and threshold bands. */
    public function testR2KpiThresholdReport(): void
    {
        $service = app(KpiThresholdReportService::class);
        $this->assertSame('RPT-KPI-01', $service->id());
        $this->assertSame([
            'kpi_name', 'kpi_purpose', 'formula', 'unit', 'frequency', 'target_value',
            'actual_value', 'variance', 'threshold_status', 'responsible_role', 'last_measured',
        ], $service->getColumns());

        $kpi = $this->kpi();
        $performance = $this->record('performance_evaluation', 'KPI-P', [
            'perf_metric_name' => 'Audit Completion Rate',
            'perf_metric_value' => 95,
            'perf_target_value' => 100,
            'perf_metric_unit' => '%',
            'perf_measurement_date' => '2026-01-31',
        ]);

        $rows = $service->rows($this->admin);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('Audit Completion Rate', $row['kpi_name']);
        $this->assertSame('Percentage of planned audits completed on time.', $row['kpi_purpose']);
        $this->assertSame('(completed_audits / planned_audits) * 100', $row['formula']);
        $this->assertSame('%', $row['unit']);
        $this->assertSame('quarterly', $row['frequency']);
        $this->assertSame(100.0, $row['target_value']);
        $this->assertSame(95.0, $row['actual_value']);
        $this->assertSame(-5.0, $row['variance']);
        $this->assertSame('on_track', $row['threshold_status']);
        $this->assertSame('quality_manager', $row['responsible_role']);
        $this->assertSame('2026-01-31', $row['last_measured']);

        $this->assertSame(-10.0, $service->calculateVariance(100, 90));
        $this->assertSame(0.0, $service->calculateVariance(0, 10));
        $this->assertSame('on_track', $service->determineThresholdStatus(9.99, 10));
        $this->assertSame('at_risk', $service->determineThresholdStatus(10, 10));
        $this->assertSame('at_risk', $service->determineThresholdStatus(20, 10));
        $this->assertSame('breached', $service->determineThresholdStatus(20.01, 10));

        $performance->record_data = array_merge($performance->record_data, ['perf_metric_value' => 85]);
        $performance->save();
        $this->assertSame('at_risk', $service->rows($this->admin)[0]['threshold_status']);
        $this->assertCount(1, $service->rows($this->admin, ['threshold_status' => 'at_risk']));

        $performance->record_data = array_merge($performance->record_data, ['perf_metric_value' => 70]);
        $performance->save();
        $this->assertSame('breached', $service->rows($this->admin)[0]['threshold_status']);
        $this->assertCount(1, $service->rows($this->admin, ['frequency' => 'quarterly']));
        $this->assertCount(1, $service->rows($this->admin, ['responsible_role' => 'quality_manager']));
        $this->assertCount(1, $service->rows($this->admin, ['kpi_name' => 'Audit']));
        $this->assertCount(0, $service->rows($this->admin, ['kpi_name' => 'Complaint']));
        $this->assertSame('Audit Completion Rate', $kpi->name['en']);
    }

    /** R3: Risk Summary — exact columns, aggregation, top risk and trend. */
    public function testR3RiskSummaryReport(): void
    {
        $service = app(RiskSummaryReportService::class);
        $this->assertSame('RPT-RISK-SUMMARY-01', $service->id());
        $this->assertSame([
            'module', 'total_risks', 'low_count', 'medium_count', 'high_count',
            'critical_count', 'average_risk_score', 'top_risk_owner',
            'top_risk_description', 'trend',
        ], $service->getColumns());

        $this->record('planning', 'RISK-OLD', [
            'plan_risk_register' => [
                ['risk_id' => 'R1', 'description' => 'Old high', 'risk_score' => 20, 'risk_level' => 'high', 'owner' => 'Owner A'],
                ['risk_id' => 'R2', 'description' => 'Old critical', 'risk_score' => 15, 'risk_level' => 'critical', 'owner' => 'Owner B'],
            ],
        ], ['common_department' => '1', 'common_created_date' => now()->subDays(40)]);

        $this->record('planning', 'RISK-NEW', [
            'plan_risk_register' => [
                ['risk_id' => 'R3', 'description' => 'New low', 'risk_score' => 2, 'risk_level' => 'low', 'owner' => 'Owner C'],
            ],
        ], ['common_department' => '2', 'common_created_date' => now()]);

        $rows = $service->rows($this->admin);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('planning', $row['module']);
        $this->assertSame(3, $row['total_risks']);
        $this->assertSame(1, $row['low_count']);
        $this->assertSame(0, $row['medium_count']);
        $this->assertSame(1, $row['high_count']);
        $this->assertSame(1, $row['critical_count']);
        $this->assertSame(12.33, $row['average_risk_score']);
        $this->assertSame('Owner A', $row['top_risk_owner']);
        $this->assertSame('Old high', $row['top_risk_description']);
        $this->assertSame('improving', $row['trend']);

        $high = $service->rows($this->admin, ['risk_level' => 'high']);
        $this->assertCount(1, $high);
        $this->assertSame(1, $high[0]['total_risks']);
        $this->assertSame(20.0, $high[0]['average_risk_score']);

        $deptOne = $service->rows($this->admin, ['department' => '1']);
        $this->assertCount(1, $deptOne);
        $this->assertSame(2, $deptOne[0]['total_risks']);

        $recent = $service->rows($this->admin, ['date_from' => now()->subDays(30)->toDateString()]);
        $this->assertCount(1, $recent);
        $this->assertSame(1, $recent[0]['total_risks']);

        $this->assertSame('improving', $service->determineTrend('planning', Carbon::now()));
        $this->assertSame('stable', $service->determineTrend('planning', Carbon::now()->subDays(120)));
        $this->assertCount(0, $service->rows($this->admin, ['module' => 'internal_audit']));
    }

    /** R4: all 3 PDFs generate; Arabic is RTL. */
    public function testR4PdfGeneration(): void
    {
        $this->seedAllReports();

        foreach ($this->services() as $class) {
            $service = app($class);
            $path = $service->generatePdf($this->admin);
            $this->assertFileExists($path);
            $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path), $class);
            $this->assertNotSame('', $service->getPdfTemplateId());
        }

        app()->setLocale('ar');
        foreach ($this->services() as $class) {
            $service = app($class);
            $path = $service->generatePdf($this->admin);
            $this->assertFileExists($path);
            $this->assertStringStartsWith('%PDF-', (string) file_get_contents($path), $class . ' ar');
            $this->assertSame('rtl', $service->build($this->admin)['direction']);
        }
        app()->setLocale('en');
    }

    /** R5: all 3 XLSX exports use the exact headers. */
    public function testR5XlsxGeneration(): void
    {
        $this->seedAllReports();

        foreach ($this->services() as $class) {
            $service = app($class);
            $path = $service->generateXlsx($this->admin);
            $this->assertFileExists($path);
            $sheet = IOFactory::load($path)->getActiveSheet()->toArray();
            $this->assertSame($service->getColumns(), array_map('strval', $sheet[0]), $class);
        }
    }

    /** R6: all 3 CSV exports use UTF-8 BOM and the exact headers. */
    public function testR6CsvGeneration(): void
    {
        $this->seedAllReports();

        foreach ($this->services() as $class) {
            $service = app($class);
            $path = $service->generateCsv($this->admin);
            $this->assertFileExists($path);
            $bytes = (string) file_get_contents($path);
            $this->assertStringStartsWith("\xEF\xBB\xBF", $bytes, $class);

            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, substr($bytes, 3));
            rewind($stream);
            $header = fgetcsv($stream);
            fclose($stream);
            $this->assertSame($service->getColumns(), $header, $class);
        }
    }

    /** R7: en/el/ar titles and column labels resolve; Arabic is RTL. */
    public function testR7MultiLanguage(): void
    {
        $this->seedAllReports();

        foreach (['en', 'el', 'ar'] as $locale) {
            app()->setLocale($locale);
            foreach ($this->services() as $class) {
                $payload = app($class)->build($this->admin);
                $this->assertNotEmpty($payload['title'], $locale . ':' . $class);
                $this->assertStringNotContainsString('flinkiso.', $payload['title'], $locale . ':' . $class);
                $this->assertNotEmpty($payload['pdf_header'], $locale . ':' . $class);
                $this->assertStringNotContainsString('flinkiso.', $payload['pdf_header'], $locale . ':' . $class);

                foreach ($payload['column_labels'] as $column => $label) {
                    $this->assertNotEmpty($label, $locale . ':' . $class . ':' . $column);
                    $this->assertStringNotContainsString('flinkiso.', $label, $locale . ':' . $class . ':' . $column);
                }
                $this->assertSame($locale === 'ar' ? 'rtl' : 'ltr', $payload['direction'], $locale . ':' . $class);

                if ($class === FieldCompletenessReportService::class) {
                    $expected = ['en' => 'Field Completeness Report', 'el' => 'Έκθεση πληρότητας πεδίων', 'ar' => 'تقرير اكتمال الحقول'][$locale];
                    $this->assertSame($expected, $payload['title'], $locale . ':title');
                }
            }
        }
        app()->setLocale('en');
    }

    /** R8: Process Owner sees only own scope; Auditor is read-only. */
    public function testR8PermissionScoping(): void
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

        DB::table('iso_record_scope_assignments')->insert([
            'user_id' => 7, 'scope_type' => 'department', 'scope_ref' => '1',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->record('planning', 'SCOPE-OWN', [
            'plan_risk_register' => [['risk_id' => 'R1', 'risk_score' => 4, 'risk_level' => 'low', 'owner' => 'Mine']],
        ], ['common_department' => '1']);
        $this->record('planning', 'SCOPE-OTHER', [
            'plan_risk_register' => [['risk_id' => 'R2', 'risk_score' => 20, 'risk_level' => 'high', 'owner' => 'Other']],
        ], ['common_department' => '2']);

        $completeness = app(FieldCompletenessReportService::class);
        $this->assertCount(2, $completeness->rows($this->admin));
        $this->assertCount(1, $completeness->rows($owner));
        $this->assertCount(2, $completeness->rows($auditor));
        $this->assertFalse(Gate::forUser($auditor)->allows('admin_iso_records_manage'));

        $risk = app(RiskSummaryReportService::class);
        $ownerRisk = $risk->rows($owner);
        $this->assertCount(1, $ownerRisk);
        $this->assertSame(1, $ownerRisk[0]['total_risks']);
        $this->assertSame('Mine', $ownerRisk[0]['top_risk_owner']);

        // KPI actuals come from scoped performance records.
        $this->kpi();
        $this->record('performance_evaluation', 'KPI-OWN', [
            'perf_metric_name' => 'Audit Completion Rate', 'perf_metric_value' => 10,
            'perf_target_value' => 100, 'perf_measurement_date' => '2026-01-01',
        ], ['common_department' => '1']);
        $this->record('performance_evaluation', 'KPI-OTHER', [
            'perf_metric_name' => 'Audit Completion Rate', 'perf_metric_value' => 20,
            'perf_target_value' => 100, 'perf_measurement_date' => '2026-01-02',
        ], ['common_department' => '2']);

        $kpiService = app(KpiThresholdReportService::class);
        $this->assertSame(10.0, $kpiService->rows($owner)[0]['actual_value']);
        $this->assertSame(20.0, $kpiService->rows($this->admin)[0]['actual_value']);

        foreach (['completeness', 'kpi', 'risk-summary'] as $segment) {
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/iso-catalog/reports/' . $segment));
            $this->assertSame('iso-catalog/reports/' . $segment, $route->uri());
            $this->assertContains('can:admin_iso_records_export', $route->gatherMiddleware());
            foreach (['csv', 'xlsx', 'pdf'] as $format) {
                $export = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/iso-catalog/reports/' . $segment . '/export/' . $format));
                $this->assertSame('iso-catalog/reports/' . $segment . '/export/{format}', $export->uri());
            }
        }

        $denied = $this->user(9, 'process_owner', 4, 'denied@example.test');
        Gate::define('admin_iso_records_export', fn ($user) => (int) $user->id !== 9);
        $this->expectException(\DomainException::class);
        $kpiService->rows($denied);
    }

    /** @return array<int, string> */
    private function services(): array
    {
        return [
            FieldCompletenessReportService::class,
            KpiThresholdReportService::class,
            RiskSummaryReportService::class,
        ];
    }

    private function seedAllReports(): void
    {
        $this->record('planning', 'SEED-RISK', [
            'plan_risk_register' => [
                ['risk_id' => 'R1', 'description' => 'Seeded risk', 'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'Seed Owner'],
            ],
            'plan_quality_objective' => 'Seeded objective',
        ]);

        $this->kpi();
        $this->record('performance_evaluation', 'SEED-KPI', [
            'perf_metric_name' => 'Audit Completion Rate', 'perf_metric_value' => 90,
            'perf_target_value' => 100, 'perf_measurement_date' => '2026-01-31',
        ]);
    }

    private function kpi(): IsoContentKpi
    {
        return IsoContentKpi::updateOrCreate(['technical_key' => 'audit_completion_rate'], [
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

    private function record(string $moduleKey, string $key, array $data, array $attributes = []): Record
    {
        $module = IsoCatalogModule::where('technical_key', $moduleKey)->firstOrFail();

        $mapped = [];
        foreach (['common_risk_level', 'common_department', 'common_process', 'common_responsible_person', 'common_due_date', 'common_version', 'common_created_date', 'status', 'common_status'] as $attribute) {
            if (array_key_exists($attribute, $data)) {
                $mapped[$attribute] = $data[$attribute];
                unset($data[$attribute]);
            }
        }

        return Record::create(array_merge([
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

    private function user(int $id, string $role, int $roleId, string $email): User
    {
        User::whereKey($id)->orWhere('email', $email)->delete();

        return User::forceCreate([
            'id' => $id, 'full_name' => ucfirst($role), 'role_name' => $role,
            'role_id' => $roleId, 'email' => $email, 'password' => 'x',
            'status' => 'active', 'created_at' => time(),
        ]);
    }
}

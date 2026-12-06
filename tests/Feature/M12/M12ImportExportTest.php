<?php

namespace Tests\Feature\M12;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\IsoCatalog\CsvImportExportService;
use App\Services\IsoCatalog\JsonImportExportService;
use App\Services\IsoCatalog\XlsxImportExportService;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/** M12.5 import/export IE1-IE10. */
class M12ImportExportTest extends TestCase
{
    use RefreshDatabase;

    private IsoCatalogModule $module;
    private IsoCatalogStandard $standard;
    private IsoCatalogEdition $edition;
    private User $admin;
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        $this->module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $this->standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $this->edition = IsoCatalogEdition::where('standard_id', $this->standard->id)->where('version_year', 2026)->firstOrFail();
        $this->admin = $this->makeUser(1, 'admin', 1, 'admin@example.test');
        $this->grantAll(1);
        $this->tmp = sys_get_temp_dir() . '/m12-5-' . uniqid();
        @mkdir($this->tmp, 0777, true);
        // rocket_test has no FlinkISO legacy reference tables; create minimal test-only reference schema.
        foreach (['departments', 'processes'] as $table) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($table)) {
                \Illuminate\Support\Facades\Schema::create($table, function ($t) { $t->increments('id'); $t->string('name')->nullable(); $t->boolean('is_active')->default(true); $t->timestamp('deleted_at')->nullable(); });
            }
            DB::table($table)->insertOrIgnore([['id' => 1, 'name' => 'Reference 1', 'is_active' => 1], ['id' => 2, 'name' => 'Reference 2', 'is_active' => 1]]);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*') ?: [] as $file) @unlink($file);
        @rmdir($this->tmp);
        parent::tearDown();
    }

    /** IE1 CsvImportValidRowsTest. */
    public function testIE1CsvImportValidRows(): void
    {
        $path = $this->csv([
            $this->validRow('IE1-A'),
            $this->validRow('IE1-B'),
            $this->validRow('IE1-C'),
        ]);
        $result = app(CsvImportExportService::class)->import($path, $this->module->id, $this->edition->id, $this->admin);
        $this->assertSame(3, $result->success_count, (string) $result->error_message);
        $this->assertSame(0, $result->fail_count);
        $this->assertFalse($result->rejected);
        $this->assertDatabaseHas('iso_records', ['technical_key' => 'IE1-A']);
        $this->assertDatabaseHas('iso_records', ['technical_key' => 'IE1-C']);
    }

    /** IE2 CsvImportBatchRejectionTest (15%). */
    public function testIE2CsvImportBatchRejection(): void
    {
        $rows = [];
        for ($i = 0; $i < 85; $i++) $rows[] = $this->validRow('IE2-OK-' . $i);
        for ($i = 0; $i < 15; $i++) $rows[] = $this->row('IE2-BAD-' . $i, ['plan_quality_objective' => '']);
        $result = app(CsvImportExportService::class)->import($this->csv($rows), $this->module->id, $this->edition->id, $this->admin);
        $this->assertTrue($result->rejected);
        $this->assertSame(0, $result->success_count);
        $this->assertSame(0, DB::table('iso_records')->where('technical_key', 'like', 'IE2-%')->count());
        $this->assertNotNull($result->failure_report_path);
        $this->assertFileExists($result->failure_report_path);
    }

    /** IE3 CsvImportPartialSuccessTest (5%). */
    public function testIE3CsvImportPartialSuccess(): void
    {
        $rows = [];
        for ($i = 0; $i < 95; $i++) $rows[] = $this->validRow('IE3-OK-' . $i);
        for ($i = 0; $i < 5; $i++) $rows[] = $this->row('IE3-BAD-' . $i, ['plan_quality_objective' => '']);
        $result = app(CsvImportExportService::class)->import($this->csv($rows), $this->module->id, $this->edition->id, $this->admin);
        $this->assertFalse($result->rejected);
        $this->assertSame(95, $result->success_count);
        $this->assertSame(5, $result->fail_count);
        $this->assertNotNull($result->failure_report_path);
        $this->assertFileExists($result->failure_report_path);
        $this->assertSame(95, DB::table('iso_records')->where('technical_key', 'like', 'IE3-OK-%')->count());
    }

    /** IE4 CsvImportVR028Test: likelihood=4 impact=5 risk_score=12 => expected 20/critical. */
    public function testIE4CsvImportVr028(): void
    {
        $register = json_encode([['risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 4, 'impact' => 5, 'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'QA', 'status' => 'open']]);
        $path = $this->csv([$this->row('IE4-BAD', ['plan_risk_register' => $register])]);
        $result = app(CsvImportExportService::class)->import($path, $this->module->id, $this->edition->id, $this->admin);
        $this->assertSame(0, $result->success_count);
        $this->assertSame(1, $result->fail_count);
        $report = $this->failureReport($result);
        // M13.2 modernization: rendered English + item index + field + expected + no raw key; not weakened.
        $this->assertStringContainsString('VR-028', $report);
        $this->assertStringContainsString('must equal the server calculation', $report);
        $this->assertStringContainsString('20', $report);              // expected score
        $this->assertStringContainsString('critical', $report);        // expected level
        $this->assertStringContainsString('risk_score', $report);      // field name
        $this->assertStringContainsString('IE4-BAD', $report);         // record/item key
        $this->assertStringContainsString('2', $report);               // item index / row_number
        $this->assertStringNotContainsString('flinkiso.validation.calculated_value', $report);
        $this->assertStringNotContainsString('flinkiso.validation.', $report);
        $this->assertDoesNotMatchRegularExpression('/:(field|max|min|format|lookup_set|target|depends_on|condition|today|timezone|scale|precision|scale_min|scale_max|allowed_mime|max_size_mb|max_files|allowed_roles|reference_field|reference_date|scope|schema_ref|schema_version|error|reason_min_length|expected|actual|rule_id)/', $report);
        $this->assertDoesNotMatchRegularExpression('/flinkiso\.(validation|fields|help|lookups|pdf|catalog|reports)\.[A-Za-z0-9_.]+/', $report);
        $this->assertDatabaseMissing('iso_records', ['technical_key' => 'IE4-BAD']);
    }

    /** IE5 CsvImportWritePolicyTest. */
    public function testIE5CsvImportWritePolicy(): void
    {
        $path = $this->csv([$this->row('IE5-BAD', ['common_status' => 'published'])]);
        $result = app(CsvImportExportService::class)->import($path, $this->module->id, $this->edition->id, $this->admin);
        $this->assertSame(0, $result->success_count);
        $this->assertSame(1, $result->fail_count);
        $this->assertStringContainsString('write_policy', $this->failureReport($result));
        $this->assertDatabaseMissing('iso_records', ['technical_key' => 'IE5-BAD']);
    }

    /** IE6 XlsxImportVR028Test. */
    public function testIE6XlsxImportVr028(): void
    {
        $register = json_encode([['risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 4, 'impact' => 5, 'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'QA', 'status' => 'open']]);
        $row = $this->row('IE6-BAD', ['plan_risk_register' => $register]);
        $headers = array_keys($row);
        $values = array_values($row);
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([$headers, $values]);
        $path = $this->tmp . '/ie6.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);
        $result = app(XlsxImportExportService::class)->import($path, $this->module->id, $this->edition->id, $this->admin);
        $this->assertSame(0, $result->success_count);
        $this->assertSame(1, $result->fail_count);
        $this->assertStringContainsString('VR-028', $this->failureReport($result));
        $this->assertDatabaseMissing('iso_records', ['technical_key' => 'IE6-BAD']);
    }

    /** IE7 JsonImportVR028Test. */
    public function testIE7JsonImportVr028(): void
    {
        $payload = json_encode([[
            'technical_key' => 'IE7-BAD',
            'plan_quality_objective' => 'Objective',
            'plan_risk_register' => [['risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 4, 'impact' => 5, 'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'QA', 'status' => 'open']],
        ]]);
        $result = app(JsonImportExportService::class)->import($payload, $this->module->id, $this->edition->id, $this->admin);
        $this->assertSame(0, $result->success_count);
        $this->assertSame(1, $result->fail_count);
        $this->assertStringContainsString('VR-028', $this->failureReport($result));
        $this->assertStringContainsString('IE7-BAD', $this->failureReport($result));
        $this->assertDatabaseMissing('iso_records', ['technical_key' => 'IE7-BAD']);
    }

    /** IE8 ExportRoundTripTest. */
    public function testIE8ExportRoundTrip(): void
    {
        $path = $this->csv([$this->validRow('IE8-SEED')]);
        app(CsvImportExportService::class)->import($path, $this->module->id, $this->edition->id, $this->admin);
        $export = app(CsvImportExportService::class)->export($this->module->id, $this->edition->id, $this->admin);
        $this->assertFileExists($export);
        $handle = fopen($export, 'rb');
        $header = fgetcsv($handle);
        if ($header) $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        $this->assertContains('technical_key', $header);
        foreach ($this->fieldHeaders() as $headerName) $this->assertContains($headerName, $header);
        $found = null;
        while (($row = fgetcsv($handle)) !== false) { $data = array_combine($header, $row); if (($data['technical_key'] ?? '') === 'IE8-SEED') $found = $data; }
        fclose($handle);
        $this->assertNotNull($found);
        $this->assertSame('Objective', $found['plan_quality_objective']);
        $this->assertSame(DB::table('iso_records')->where('technical_key', 'IE8-SEED')->value('common_department'), $found['common_department']);
    }

    /** IE9 PermissionDeniedImportTest. */
    public function testIE9PermissionDeniedImport(): void
    {
        $owner = $this->makeUser(7, 'process_owner', 4, 'owner@example.test');
        Gate::define('admin_iso_records_import', fn ($user) => (int) $user->id === 7);
        Gate::define('admin_iso_records_export', fn ($user) => (int) $user->id === 7);
        Gate::define('admin_iso_records_list', fn () => true);
        Gate::define('admin_iso_records_manage', fn () => false);
        DB::table('iso_record_scope_assignments')->insert(['user_id' => 7, 'scope_type' => 'department', 'scope_ref' => '1', 'created_at' => now(), 'updated_at' => now()]);

        $path = $this->csv([$this->row('IE9-OUTSIDE', ['common_department' => 2])]);
        $result = app(CsvImportExportService::class)->import($path, $this->module->id, $this->edition->id, $owner);
        $this->assertSame(0, $result->success_count);
        $this->assertSame(1, $result->fail_count);
        $this->assertDatabaseMissing('iso_records', ['technical_key' => 'IE9-OUTSIDE']);

        $auditor = $this->makeUser(8, 'auditor', 3, 'aud@example.test');
        Gate::define('admin_iso_records_import', fn ($user) => (int) $user->id === 7); // auditor no import
        $this->expectException(\DomainException::class);
        app(CsvImportExportService::class)->import($path, $this->module->id, $this->edition->id, $auditor);
    }

    /** IE10 AttachmentMimeValidationTest. */
    public function testIE10AttachmentMimeValidation(): void
    {
        $field = \App\Models\IsoCatalogField::where('technical_key', 'qms_doc_attachment')->with('validationRules')->firstOrFail();
        $service = app(CsvImportExportService::class);
        $method = new \ReflectionMethod($service, 'assertAttachmentPolicy');
        $method->setAccessible(true);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $method->invoke($service, ['record_data' => ['qms_doc_attachment' => 'application/x-msdownload']], [$field]);
    }

    /** @return array<string, string> technical_key => header */
    private function fieldHeaders(): array
    {
        $headers = [];
        foreach (\App\Models\IsoCatalogField::where('status', 'active')->where(fn ($q) => $q->where('module_key', 'planning')->orWhere('module_key', 'ALL'))->orderBy('display_order')->get() as $field) {
            $headers[$field->technical_key] = (string) ($field->import_export_key ?: $field->technical_key);
        }
        return $headers;
    }

    private function validRow(string $key): array { return $this->row($key, []); }

    private function row(string $key, array $overrides): array
    {
        $row = [
            'technical_key' => $key,
            'plan_quality_objective' => 'Objective',
            'plan_risk_register' => json_encode([['risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 2, 'impact' => 2, 'risk_score' => 4, 'risk_level' => 'low', 'owner' => 'QA', 'status' => 'open']]),
            'common_responsible_person' => 1,
            'common_department' => 1,
            'common_process' => 1,
            'common_risk_level' => 'low',
            'common_version' => '1',
        ];
        return array_merge($row, $overrides);
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function csv(array $rows): string
    {
        $headers = ['technical_key'];
        foreach ($rows as $row) foreach (array_keys($row) as $key) if (!in_array($key, $headers, true)) $headers[] = $key;
        $stream = fopen('php://temp', 'w+b'); fwrite($stream, "\xEF\xBB\xBF"); fputcsv($stream, $headers);
        foreach ($rows as $row) { $line = []; foreach ($headers as $h) $line[] = $row[$h] ?? ''; fputcsv($stream, $line); }
        rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
        $path = $this->tmp . '/import-' . uniqid() . '.csv'; file_put_contents($path, $csv); return $path;
    }

    private function failureReport(\App\Services\IsoCatalog\ImportResult $result): string
    {
        $this->assertNotNull($result->failure_report_path);
        return (string) file_get_contents((string) $result->failure_report_path);
    }

    private function makeUser(int $id, string $role, int $roleId, string $email): User
    {
        // Reference tables created in setUp force an implicit commit on MySQL, so
        // rows from an earlier test can survive; reset this known id deterministically.
        User::whereKey($id)->delete();
        return User::forceCreate(['id' => $id, 'full_name' => ucfirst($role), 'role_name' => $role, 'role_id' => $roleId, 'email' => $email, 'password' => 'x', 'status' => 'active', 'created_at' => time()]);
    }

    private function grantAll(int $userId): void
    {
        foreach (['admin_iso_records_list','admin_iso_records_manage','admin_iso_records_submit','admin_iso_records_review','admin_iso_records_approve','admin_iso_records_publish','admin_iso_records_override','admin_iso_records_import','admin_iso_records_export'] as $gate) Gate::define($gate, fn ($user) => (int) $user->id === $userId);
    }
}

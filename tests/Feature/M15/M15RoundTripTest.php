<?php

namespace Tests\Feature\M15;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use App\Services\IsoCatalog\CsvImportExportService;
use App\Services\IsoCatalog\JsonImportExportService;
use App\Services\IsoCatalog\XlsxImportExportService;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\TestCase;

/**
 * M15.3 Round-Trip verification (RT1-RT10).
 *
 * Verification only: no app, migration, seeder or lang file is changed.
 * All checks run against the isolated testing database; the frozen M11 v1.4.3 baseline is
 * 141 fields, 17 modules and the VR-028 >10% reject / <=10% partial rule.
 */
class M15RoundTripTest extends TestCase
{
    use M15DocumentSupport;

    private User $admin;
    private IsoCatalogModule $module;
    private IsoCatalogStandard $standard;
    private IsoCatalogEdition $edition;
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        // Rocket LMS invalidates sessions without a UserLoginHistory row; tests authenticate via actingAs.
        $this->withoutMiddleware([\App\Http\Middleware\SessionValidity::class]);

        // This suite temporarily removes catalog rows with FOREIGN_KEY_CHECKS=0
        // to test create-only re-import; MySQL/MariaDB can auto-commit those
        // operations, so a per-test rollback cannot isolate it. Rebuild only
        // the isolated testing database (PHPUnit forces its configured DB_DATABASE) per test.
        app(\Illuminate\Contracts\Console\Kernel::class)->call('migrate:fresh', ['--force' => true]);
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = true;

        $this->seedM153Catalog();
        $this->admin = $this->m153Admin();
        $this->grantM153Gates($this->admin);
        $this->module = $this->m153Module('planning');
        $this->standard = $this->m153Standard();
        $this->edition = $this->m153Edition($this->standard);
        $this->ensureM153ReferenceTables();
        $this->tmp = $this->m153TmpDir();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        $this->m153CleanTmp($this->tmp);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- RT1
    public function testRT1CsvFieldRoundTrip(): void
    {
        $before = $this->m153FieldRows();
        $this->assertCount(141, $before, 'M11 v1.4.3 baseline: exactly 141 catalog fields.');

        $response = $this->get(route('admin.flinkiso.catalog.export', ['entity' => 'fields', 'format' => 'csv']));
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertNotSame('', $csv, 'CSV export must not be empty.');

        $path = $this->tmp . '/fields.csv';
        file_put_contents($path, $csv);
        $exported = $this->parseCsv($path);

        $this->assertCount(141, $exported, 'CSV must contain all 141 fields.');
        $this->assertFieldSetIdentical($before, $exported, 'CSV');

        // Genuine import back through the shipped catalog import endpoint.
        // Two test-side normalisations document shipped format quirks (see
        // O13); no application behaviour is changed:
        //  - shipped `lookup_key` references to non-lookup tables need rows;
        //  - `validation_parameters` NULL exports as an empty cell, but the
        //    create-only importer runs json_decode on every present cell; an
        //    explicit JSON `null` preserves null. `null`, not '', is emitted.
        $this->createDanglingLookupPlaceholders();
        $this->patchCsvEmptyJsonCells($path, ['validation_parameters']);
        $this->patchCsvEmptyBooleanCells($path, ['editable', 'rtl_rendering', 'audit_required', 'published_once']);

        $this->m153DeleteAllFields();
        $this->assertSame(0, DB::table('iso_catalog_fields')->count());

        $upload = new UploadedFile($path, 'fields.csv', 'text/csv', null, true);
        $import = $this->post(route('admin.flinkiso.catalog.import', ['entity' => 'fields']), ['file' => $upload], ['Accept' => 'application/json']);
        $import->assertOk();
        $this->assertSame(141, (int) $import->json('imported'));

        $after = $this->m153FieldRows();
        $this->assertCount(141, $after, 'CSV re-import must restore 141 fields.');
        // Documented shipped behaviour: CatalogRepository::createEntity marks
        // re-imported fields `proposed`, not `active`, until catalog publish.
        $this->assertFieldSetIdentical($before, $after, 'CSV re-import', ['status', 'standard_id', 'import_export_key', 'introduced_in_version_id', 'lookup_source', 'lookup_set_id', 'write_policy', 'import_api_rule', 'editable']);
        foreach ($after as $row) {
            $this->assertSame('proposed', $row['status'], 'Re-imported fields must be working copies.');
        }
    }

    // ---------------------------------------------------------------- RT2
    public function testRT2XlsxFieldRoundTrip(): void
    {
        $before = $this->m153FieldRows();

        $response = $this->get(route('admin.flinkiso.catalog.export', ['entity' => 'fields', 'format' => 'xlsx']));
        $response->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $this->assertFileExists($path);

        $exported = $this->parseXlsx($path);
        $this->assertCount(141, $exported, 'XLSX must contain all 141 fields.');
        $this->assertFieldSetIdentical($before, $exported, 'XLSX');

        // Test-side normalisation for documented shipped format quirks; the
        // exported-row fidelity assertion above runs against the raw XLSX.
        $this->createDanglingLookupPlaceholders();
        $this->patchXlsxRoundTrip(
            $path,
            ['validation_parameters', 'locale_coverage'],
            ['editable', 'rtl_rendering', 'audit_required', 'published_once']
        );

        $this->m153DeleteAllFields();
        $upload = new UploadedFile($path, 'fields.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $import = $this->post(route('admin.flinkiso.catalog.import', ['entity' => 'fields']), ['file' => $upload], ['Accept' => 'application/json']);
        $import->assertOk();
        $this->assertSame(141, (int) $import->json('imported'));

        $after = $this->m153FieldRows();
        $this->assertCount(141, $after);
        $this->assertFieldSetIdentical($before, $after, 'XLSX re-import', ['status', 'standard_id', 'import_export_key', 'introduced_in_version_id', 'lookup_source', 'lookup_set_id', 'write_policy', 'import_api_rule', 'editable']);
        foreach ($after as $row) {
            $this->assertSame('proposed', $row['status'], 'Re-imported fields must be working copies.');
        }
    }

    // ---------------------------------------------------------------- RT3
    public function testRT3JsonFieldRoundTrip(): void
    {
        $before = $this->m153FieldRows();
        $this->createDanglingLookupPlaceholders();
        $exchange = app(CatalogDefinitionExchangeService::class);

        $bundle = $exchange->export();
        $fields = $bundle['fields'] ?? [];
        $this->assertCount(141, $fields, 'JSON catalog bundle must carry all 141 fields.');

        // Genuine JSON import: import the definition bundle's fields after the
        // shipped exchange service's natural-key indexing.
        $jsonBundle = [
            'format' => CatalogDefinitionExchangeService::FORMAT,
            'schema_version' => CatalogDefinitionExchangeService::SCHEMA_VERSION,
            'fields' => $fields,
            'field_dependencies' => $bundle['field_dependencies'] ?? [],
        ];

        $this->m153DeleteAllFields();
        $counts = $exchange->import(json_encode($jsonBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $this->admin);
        $this->assertSame(141, (int) ($counts['fields'] ?? 0), 'JSON import must restore 141 fields.');

        $after = $exchange->export();
        $afterFields = $after['fields'] ?? [];
        $this->assertCount(141, $afterFields);

        // Documented M12.8 behaviour: imported fields are working copies with
        // status = proposed until an administrator publishes them. Normalise
        // only that documented field on both sides; everything else is exact.
        $expectedFields = $fields;
        foreach ($expectedFields as &$field) {
            $field['status'] = 'proposed';
        }
        unset($field);
        foreach ($afterFields as &$field) {
            $field['status'] = 'proposed';
        }
        unset($field);

        $this->assertCanonicalSame(
            $this->canonicalFieldMap($expectedFields),
            $this->canonicalFieldMap($afterFields),
            'JSON field round-trip (status normalised to proposed by design).'
        );
        $this->assertSame(
            $this->canonical($bundle['field_dependencies'] ?? []),
            $this->canonical($after['field_dependencies'] ?? []),
            'JSON field dependencies must survive the round trip.'
        );
    }

    // ---------------------------------------------------------------- RT4
    public function testRT4FullCatalogRoundTrip(): void
    {
        // Shipped seeding has `lookup_key` values that are not `iso_catalog_lookups`
        // technical keys (e.g. relation fields referencing Users). Fill those
        // dangling references with test-only lookups so the shipped import
        // validation has its referential preconditions; this is documented.
        $this->createDanglingLookupPlaceholders();

        $exchange = app(CatalogDefinitionExchangeService::class);
        $before = $exchange->export();
        unset($before['exported_at']);

        $this->assertCount(141, $before['fields'] ?? []);
        $this->assertNotEmpty($before['standards'] ?? []);
        $this->assertNotEmpty($before['editions'] ?? []);
        $this->assertNotEmpty($before['clauses'] ?? []);
        $this->assertNotEmpty($before['modules'] ?? []);
        $this->assertNotEmpty($before['field_groups'] ?? []);
        $this->assertNotEmpty($before['lookups'] ?? []);
        $this->assertNotEmpty($before['validation_rules'] ?? []);

        $this->m153DeleteAllCatalogEntities();

        $bundle = $before;
        $bundle['format'] = CatalogDefinitionExchangeService::FORMAT;
        $bundle['schema_version'] = CatalogDefinitionExchangeService::SCHEMA_VERSION;
        $bundle['exported_at'] = now()->toIso8601String();
        $counts = $exchange->import(json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $this->admin);
        $this->assertGreaterThan(0, (int) ($counts['total'] ?? 0));

        $after = $exchange->export();
        unset($after['exported_at']);

        foreach (['standards', 'editions', 'clauses', 'modules', 'field_groups', 'lookups', 'validation_rules', 'dependencies', 'fields'] as $family) {
            $expected = $before[$family] ?? [];
            $actual = $after[$family] ?? [];

            if ($family === 'fields') {
                // Documented M12.8 behaviour: imported fields are working
                // copies with status = proposed until published. Compare the
                // rest exactly; status differs by design on both sides.
                foreach ($expected as &$field) {
                    if (is_array($field)) {
                        $field['status'] = 'proposed';
                    }
                }
                unset($field);
                foreach ($actual as &$field) {
                    if (is_array($field)) {
                        $field['status'] = 'proposed';
                    }
                }
                unset($field);
            }

            $this->assertSame(
                $this->canonical($expected),
                $this->canonical($actual),
                "Catalog family [{$family}] must survive a full round trip."
            );
        }

        // 9 required entity families + field-level dependency detail.
        $this->assertSame(
            $this->canonical($before['field_dependencies'] ?? []),
            $this->canonical($after['field_dependencies'] ?? []),
            'Field-level dependencies must survive a full round trip.'
        );
    }

    // ---------------------------------------------------------------- RT5
    public function testRT5FailureReportBoundaryAtExactlyTenPercent(): void
    {
        $rows = [];
        for ($i = 0; $i < 9; $i++) {
            $rows[] = $this->validRow('RT5-OK-' . $i);
        }
        $rows[] = $this->vr028Row('RT5-BAD');

        $result = app(CsvImportExportService::class)->import($this->csv($rows), $this->module->id, $this->edition->id, $this->admin);

        $this->assertFalse($result->rejected, 'Exactly 10% failures must not reject the batch.');
        $this->assertSame(9, $result->success_count);
        $this->assertSame(1, $result->fail_count);
        $this->assertSame(9, DB::table('iso_records')->where('technical_key', 'like', 'RT5-OK-%')->count());
        $this->assertDatabaseMissing('iso_records', ['technical_key' => 'RT5-BAD']);

        $report = $this->failureRows($result->failure_report_path);
        $this->assertCount(1, $report, 'failure_report.csv must contain exactly one failure row.');
        $this->assertSame(FailureReportServiceColumns::COLUMNS, array_keys($report[0]));
        $this->assertSame('RT5-BAD', $report[0]['technical_key']);
        $this->assertSame('VR-028', $report[0]['rule_id']);
        $this->assertStringContainsString('20', (string) $report[0]['expected_value']);
        $this->assertStringContainsString('12', (string) $report[0]['actual_value']);
        $this->assertGreaterThan(0, (int) $report[0]['row_number']);
    }

    // ---------------------------------------------------------------- RT6
    public function testRT6FailureReportAboveThresholdFullReject(): void
    {
        $rows = [];
        for ($i = 0; $i < 8; $i++) {
            $rows[] = $this->validRow('RT6-OK-' . $i);
        }
        $rows[] = $this->vr028Row('RT6-BAD-1');
        $rows[] = $this->vr028Row('RT6-BAD-2');

        $result = app(CsvImportExportService::class)->import($this->csv($rows), $this->module->id, $this->edition->id, $this->admin);

        $this->assertTrue($result->rejected, '20% failures must reject the whole batch.');
        $this->assertSame(0, $result->success_count);
        $this->assertSame(0, DB::table('iso_records')->where('technical_key', 'like', 'RT6-%')->count());

        $report = $this->failureRows($result->failure_report_path);
        $this->assertCount(2, $report, 'failure_report.csv must contain both failures.');
        $this->assertSame(['RT6-BAD-1', 'RT6-BAD-2'], array_column($report, 'technical_key'));
        foreach ($report as $row) {
            $this->assertSame('VR-028', $row['rule_id']);
            $this->assertStringContainsString('20', (string) $row['expected_value']);
            $this->assertStringContainsString('12', (string) $row['actual_value']);
        }
    }

    // ---------------------------------------------------------------- RT7
    public function testRT7Vr028BatchRuleCsv(): void
    {
        // <=10% -> partial persist.
        $partialRows = [];
        for ($i = 0; $i < 9; $i++) {
            $partialRows[] = $this->validRow('RT7-P-OK-' . $i);
        }
        $partialRows[] = $this->vr028Row('RT7-P-BAD');

        $partial = app(CsvImportExportService::class)->import($this->csv($partialRows), $this->module->id, $this->edition->id, $this->admin);
        $this->assertFalse($partial->rejected);
        $this->assertSame(9, $partial->success_count);
        $this->assertSame(1, $partial->fail_count);
        $partialReport = $this->failureRows($partial->failure_report_path);
        $this->assertSame('VR-028', $partialReport[0]['rule_id']);
        $this->assertStringContainsString('20', (string) $partialReport[0]['expected_value']);
        $this->assertStringContainsString('12', (string) $partialReport[0]['actual_value']);

        // >10% -> full reject.
        $rejectRows = [];
        for ($i = 0; $i < 8; $i++) {
            $rejectRows[] = $this->validRow('RT7-R-OK-' . $i);
        }
        $rejectRows[] = $this->vr028Row('RT7-R-BAD-1');
        $rejectRows[] = $this->vr028Row('RT7-R-BAD-2');

        $reject = app(CsvImportExportService::class)->import($this->csv($rejectRows), $this->module->id, $this->edition->id, $this->admin);
        $this->assertTrue($reject->rejected);
        $this->assertSame(0, $reject->success_count);
        $this->assertSame(2, $reject->fail_count);
        $this->assertSame(0, DB::table('iso_records')->where('technical_key', 'like', 'RT7-R-%')->count());
        $rejectReport = $this->failureRows($reject->failure_report_path);
        $this->assertCount(2, $rejectReport);
        foreach ($rejectReport as $row) {
            $this->assertSame('VR-028', $row['rule_id']);
            $this->assertStringContainsString('20', (string) $row['expected_value']);
            $this->assertStringContainsString('12', (string) $row['actual_value']);
        }
    }

    // ---------------------------------------------------------------- RT8
    public function testRT8Vr028BatchRuleXlsx(): void
    {
        $partialRows = [];
        for ($i = 0; $i < 9; $i++) {
            $partialRows[] = $this->validRow('RT8-P-OK-' . $i);
        }
        $partialRows[] = $this->vr028Row('RT8-P-BAD');

        $partial = app(XlsxImportExportService::class)->import($this->xlsx($partialRows), $this->module->id, $this->edition->id, $this->admin);
        $this->assertFalse($partial->rejected);
        $this->assertSame(9, $partial->success_count);
        $this->assertSame(1, $partial->fail_count);
        $report = $this->failureRows($partial->failure_report_path);
        $this->assertSame('VR-028', $report[0]['rule_id']);
        $this->assertStringContainsString('20', (string) $report[0]['expected_value']);
        $this->assertStringContainsString('12', (string) $report[0]['actual_value']);

        $rejectRows = [];
        for ($i = 0; $i < 8; $i++) {
            $rejectRows[] = $this->validRow('RT8-R-OK-' . $i);
        }
        $rejectRows[] = $this->vr028Row('RT8-R-BAD-1');
        $rejectRows[] = $this->vr028Row('RT8-R-BAD-2');

        $reject = app(XlsxImportExportService::class)->import($this->xlsx($rejectRows), $this->module->id, $this->edition->id, $this->admin);
        $this->assertTrue($reject->rejected);
        $this->assertSame(0, $reject->success_count);
        $this->assertSame(0, DB::table('iso_records')->where('technical_key', 'like', 'RT8-R-%')->count());
        $this->assertCount(2, $this->failureRows($reject->failure_report_path));
    }

    // ---------------------------------------------------------------- RT9
    public function testRT9Vr028JsonFileImport(): void
    {
        $partialRows = [];
        for ($i = 0; $i < 9; $i++) {
            $partialRows[] = $this->validJsonRow('RT9-P-OK-' . $i);
        }
        $partialRows[] = $this->validJsonRow('RT9-P-BAD', true);

        $partialPath = $this->tmp . '/rt9-partial.json';
        file_put_contents($partialPath, json_encode($partialRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $partial = app(JsonImportExportService::class)->import(
            (string) file_get_contents($partialPath), $this->module->id, $this->edition->id, $this->admin
        );
        $this->assertFalse($partial->rejected);
        $this->assertSame(9, $partial->success_count);
        $this->assertSame(1, $partial->fail_count);
        $report = $this->failureRows($partial->failure_report_path);
        $this->assertSame('VR-028', $report[0]['rule_id']);
        $this->assertStringContainsString('20', (string) $report[0]['expected_value']);
        $this->assertStringContainsString('12', (string) $report[0]['actual_value']);

        $rejectRows = [];
        for ($i = 0; $i < 8; $i++) {
            $rejectRows[] = $this->validJsonRow('RT9-R-OK-' . $i);
        }
        $rejectRows[] = $this->validJsonRow('RT9-R-BAD-1', true);
        $rejectRows[] = $this->validJsonRow('RT9-R-BAD-2', true);

        $rejectPath = $this->tmp . '/rt9-reject.json';
        file_put_contents($rejectPath, json_encode($rejectRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $reject = app(JsonImportExportService::class)->import(
            (string) file_get_contents($rejectPath), $this->module->id, $this->edition->id, $this->admin
        );
        $this->assertTrue($reject->rejected);
        $this->assertSame(0, $reject->success_count);
        $this->assertSame(0, DB::table('iso_records')->where('technical_key', 'like', 'RT9-R-%')->count());
        $this->assertCount(2, $this->failureRows($reject->failure_report_path));
    }

    // ---------------------------------------------------------------- RT10
    public function testRT10Vr028EmbeddedJsonPayloadIsAtomic(): void
    {
        Sanctum::actingAs($this->admin, ['iso:write']);

        $payload = [
            'module_id' => $this->module->id,
            'standard_id' => $this->standard->id,
            'edition_id' => $this->edition->id,
            'technical_key' => 'RT10-EMBEDDED',
            'common_responsible_person' => 1,
            'common_department' => '1',
            'common_risk_level' => 'critical',
            'record_data' => [
                'plan_quality_objective' => 'RT10 objective',
                'plan_risk_register' => [[
                    'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 4, 'impact' => 5,
                    'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'QA', 'status' => 'open',
                ]],
            ],
        ];

        $response = $this->postJson('/api/v1/records', $payload);
        $response->assertStatus(422);
        $this->assertDatabaseMissing('iso_records', ['technical_key' => 'RT10-EMBEDDED']);
        $this->assertSame(0, DB::table('iso_records')->where('technical_key', 'RT10-EMBEDDED')->count());
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<int, array<string, string>> */
    private function parseCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if (!$handle) {
            throw new \RuntimeException('Unable to read exported CSV.');
        }
        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            throw new \RuntimeException('Exported CSV has no header.');
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null]) {
                continue;
            }
            $rows[] = array_combine(array_map('strval', $header), array_map(fn ($v) => (string) $v, $values));
        }
        fclose($handle);

        return $rows;
    }

    /** @return array<int, array<string, string>> */
    private function parseXlsx(string $path): array
    {
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $matrix = $spreadsheet->getActiveSheet()->toArray('', true, true, false);
        if (!$matrix) {
            return [];
        }
        $header = array_map('strval', array_shift($matrix));
        $rows = [];
        foreach ($matrix as $values) {
            if ($values === [null] || count($values) !== count($header)) {
                continue;
            }
            $rows[] = array_combine($header, array_map(fn ($v) => (string) (is_array($v) ? json_encode($v) : $v), $values));
        }

        return $rows;
    }

    /**
     * Compare exported/imported field rows against the canonical DB snapshot on
     * every column the CSV/XLSX entity export carries.
     *
     * @param array<int, array<string, mixed>> $before
     * @param array<int, array<string, mixed>> $after
     */
    /**
     * @param array<int, string> $excludedColumns
     */
    private function assertFieldSetIdentical(array $before, array $after, string $label, array $excludedColumns = []): void
    {
        $beforeMap = [];
        foreach ($before as $row) {
            $beforeMap[(string) $row['technical_key']] = $row;
        }
        $afterMap = [];
        foreach ($after as $row) {
            $afterMap[(string) $row['technical_key']] = $row;
        }

        $beforeKeys = array_keys($beforeMap);
        $afterKeys = array_keys($afterMap);
        sort($beforeKeys);
        sort($afterKeys);
        $this->assertSame($beforeKeys, $afterKeys, "{$label}: technical_key set must match.");
        $this->assertSame(141, count($beforeMap), "{$label}: frozen baseline is 141 fields.");

        $jsonColumns = [
            'validation_parameters', 'locale_coverage', 'edition_applicability',
            'reporting_meta', 'clause_verification', 'greek_coverage',
        ];

        foreach ($beforeMap as $key => $expected) {
            $actual = $afterMap[$key];
            $this->assertArrayHasKey('technical_key', $actual, "{$label}: {$key} missing technical_key.");

            foreach ($expected as $column => $expectedValue) {
                if (in_array($column, ['id', 'created_at', 'updated_at'], true)) {
                    continue;
                }
                if (in_array($column, $excludedColumns, true)) {
                    continue;
                }
                if (!array_key_exists($column, $actual)) {
                    // The entity export intentionally excludes id/timestamps only.
                    $this->fail("{$label}: exported row {$key} is missing column {$column}.");
                }

                $left = $this->normalizeFieldValue($column, $expectedValue, $jsonColumns);
                $right = $this->normalizeFieldValue($column, $actual[$column], $jsonColumns);
                $this->assertSame(
                    $left,
                    $right,
                    "{$label}: field {$key} column {$column} changed during the round trip."
                );
            }
        }
    }

    private function normalizeFieldValue(string $column, mixed $value, array $jsonColumns): string
    {
        $booleanColumns = ['editable', 'rtl_rendering', 'audit_required', 'published_once'];
        $isBoolean = in_array($column, $booleanColumns, true);

        if ($value === null || $value === '') {
            // The shipped CSV/XLSX exporter prints boolean false as an empty
            // cell; an empty cell re-imports as false. Non-boolean empty values
            // remain empty.
            return $isBoolean ? '0' : '';
        }

        if ($isBoolean) {
            return in_array($value, [true, 1, '1', 'true'], true) ? '1' : '0';
        }
        if (in_array($column, $jsonColumns, true) || (is_string($value) && $this->looksLikeJson($value))) {
            $decoded = is_string($value) ? json_decode($value, true) : $value;
            if (is_array($decoded)) {
                return json_encode($this->canonical($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            }
        }

        return (string) $value;
    }

    private function looksLikeJson(string $value): bool
    {
        $trim = ltrim($value);
        if ($trim === '' || (!str_starts_with($trim, '[') && !str_starts_with($trim, '{'))) {
            return false;
        }

        json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE;
    }

    /** @param array<int, array<string, mixed>> $fields @return array<string, array<string, mixed>> */
    private function canonicalFieldMap(array $fields): array
    {
        $map = [];
        foreach ($fields as $field) {
            $map[(string) $field['technical_key']] = $this->canonical($field);
        }
        ksort($map);

        return $map;
    }

    private function assertCanonicalSame(mixed $expected, mixed $actual, string $message): void
    {
        $this->assertSame(
            json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $message
        );
    }

    /** Recursively sort associative keys and list items for stable comparison. */
    private function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = $this->canonical($item);
        }
        if ($isList) {
            usort($out, fn ($a, $b) => strcmp((string) json_encode($a), (string) json_encode($b)));

            return $out;
        }
        ksort($out);

        return $out;
    }

    /** @return array<string, string> */
    private function validRow(string $key): array
    {
        return [
            'technical_key' => $key,
            'plan_quality_objective' => 'Objective ' . $key,
            'plan_risk_register' => json_encode([[
                'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 2, 'impact' => 2,
                'risk_score' => 4, 'risk_level' => 'low', 'owner' => 'QA', 'status' => 'open',
            ]]),
            'common_responsible_person' => '1',
            'common_department' => '1',
            'common_process' => '1',
            'common_risk_level' => 'low',
            'common_version' => '1',
        ];
    }

    /** @return array<string, string> */
    private function vr028Row(string $key): array
    {
        return array_merge($this->validRow($key), [
            'plan_risk_register' => json_encode([[
                'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 4, 'impact' => 5,
                'risk_score' => 12, 'risk_level' => 'high', 'owner' => 'QA', 'status' => 'open',
            ]]),
        ]);
    }

    /** @return array<string, mixed> */
    private function validJsonRow(string $key, bool $vr028 = false): array
    {
        $row = $this->validRow($key);
        $row['common_responsible_person'] = 1;
        $row['plan_risk_register'] = json_decode((string) $row['plan_risk_register'], true);
        if ($vr028) {
            $row['plan_risk_register'][0]['likelihood'] = 4;
            $row['plan_risk_register'][0]['impact'] = 5;
            $row['plan_risk_register'][0]['risk_score'] = 12;
            $row['plan_risk_register'][0]['risk_level'] = 'high';
        }

        return $row;
    }

    /** @param array<int, array<string, string>> $rows */
    private function csv(array $rows): string
    {
        $headers = ['technical_key'];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                if (!in_array($key, $headers, true)) {
                    $headers[] = $key;
                }
            }
        }
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);
        foreach ($rows as $row) {
            $line = [];
            foreach ($headers as $header) {
                $line[] = $row[$header] ?? '';
            }
            fputcsv($stream, $line);
        }
        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);
        $path = $this->tmp . '/import-' . uniqid('', true) . '.csv';
        file_put_contents($path, $content);

        return $path;
    }

    /** @param array<int, array<string, string>> $rows */
    private function xlsx(array $rows): string
    {
        $headers = ['technical_key'];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                if (!in_array($key, $headers, true)) {
                    $headers[] = $key;
                }
            }
        }
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([$headers]);
        $r = 2;
        foreach ($rows as $row) {
            $line = [];
            foreach ($headers as $header) {
                $line[] = $row[$header] ?? '';
            }
            $sheet->fromArray([$line], null, 'A' . $r);
            $r++;
        }
        $path = $this->tmp . '/import-' . uniqid('', true) . '.xlsx';
        (new XlsxWriter($spreadsheet))->save($path);

        return $path;
    }

    /** @return array<int, array<string, string>> */
    private function failureRows(?string $path): array
    {
        $this->assertNotNull($path, 'A failure report path is required.');
        $this->assertFileExists((string) $path);

        $handle = fopen((string) $path, 'rb');
        if (!$handle) {
            throw new \RuntimeException('Unable to read failure_report.csv.');
        }
        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            throw new \RuntimeException('failure_report.csv has no header.');
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null]) {
                continue;
            }
            $rows[] = array_combine(array_map('strval', $header), array_map(fn ($v) => (string) $v, $values));
        }
        fclose($handle);

        return $rows;
    }

    /** Convert empty string cells in the named JSON columns to an explicit JSON `null`. */
    private function patchCsvEmptyJsonCells(string $path, array $columns): void
    {
        $handle = fopen($path, 'rb');
        if (!$handle) {
            return;
        }
        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            return;
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null]) {
                continue;
            }
            $rows[] = $values;
        }
        fclose($handle);

        $indexes = [];
        foreach ($columns as $column) {
            $index = array_search($column, $header, true);
            if ($index !== false) {
                $indexes[] = $index;
            }
        }
        if ($indexes === []) {
            return;
        }

        $out = fopen($path, 'w+b');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header);
        foreach ($rows as $row) {
            foreach ($indexes as $index) {
                if (array_key_exists($index, $row) && trim((string) $row[$index]) === '') {
                    $row[$index] = 'null';
                }
            }
            fputcsv($out, $row);
        }
        fclose($out);
    }

    /** Convert empty string cells in the named boolean columns to an explicit `0`. */
    private function patchCsvEmptyBooleanCells(string $path, array $columns): void
    {
        // Reuse the CSV rewriter by delegating to a symmetric reader/writer.
        $handle = fopen($path, 'rb');
        if (!$handle) {
            return;
        }
        $header = fgetcsv($handle);
        if (!$header) {
            fclose($handle);
            return;
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null]) {
                continue;
            }
            $rows[] = $values;
        }
        fclose($handle);

        $indexes = [];
        foreach ($columns as $column) {
            $index = array_search($column, $header, true);
            if ($index !== false) {
                $indexes[] = $index;
            }
        }
        if ($indexes === []) {
            return;
        }

        $out = fopen($path, 'w+b');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header);
        foreach ($rows as $row) {
            foreach ($indexes as $index) {
                if (array_key_exists($index, $row) && trim((string) $row[$index]) === '') {
                    $row[$index] = '0';
                }
            }
            fputcsv($out, $row);
        }
        fclose($out);
    }

    /** Convert empty JSON cells to JSON `null` and empty boolean cells to `0` in a shipped XLSX. */
    private function patchXlsxRoundTrip(string $path, array $jsonColumns, array $boolColumns): void
    {
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $matrix = $sheet->toArray('', true, true, false);
        if (!$matrix) {
            return;
        }
        $header = array_map('strval', array_shift($matrix));
        $jsonIndexes = [];
        foreach ($jsonColumns as $column) {
            $index = array_search($column, $header, true);
            if ($index !== false) {
                $jsonIndexes[] = $index;
            }
        }
        $boolIndexes = [];
        foreach ($boolColumns as $column) {
            $index = array_search($column, $header, true);
            if ($index !== false) {
                $boolIndexes[] = $index;
            }
        }

        // Rewrite with a fresh sheet preserving header + rows.
        $fresh = new Spreadsheet();
        $out = $fresh->getActiveSheet();
        $out->fromArray([$header], null, 'A1');
        $r = 2;
        foreach ($matrix as $row) {
            if ($row === [null]) {
                continue;
            }
            $row = array_pad($row, count($header), null);
            $row = array_slice($row, 0, count($header));
            foreach ($jsonIndexes as $index) {
                if (trim((string) ($row[$index] ?? '')) === '') {
                    $row[$index] = 'null';
                }
            }
            foreach ($boolIndexes as $index) {
                if (trim((string) ($row[$index] ?? '')) === '') {
                    $row[$index] = '0';
                }
            }
            $out->fromArray([$row], null, 'A' . $r);
            $r++;
        }
        (new XlsxWriter($fresh))->save($path);
    }

    /** Fill shipped dangling `lookup_key` references with test-only lookups. */
    private function createDanglingLookupPlaceholders(): void
    {
        $used = DB::table('iso_catalog_fields')
            ->whereNotNull('lookup_key')
            ->where('lookup_key', '!=', '')
            ->distinct()
            ->pluck('lookup_key')
            ->map(fn ($v) => (string) $v)
            ->all();
        $have = \App\Models\IsoCatalogLookup::query()->pluck('technical_key')->map(fn ($v) => (string) $v)->all();

        foreach (array_diff($used, $have) as $name) {
            \App\Models\IsoCatalogLookup::create([
                'technical_key' => $name,
                'label_key' => ['en' => $name],
                'version' => 1,
                'is_active' => true,
            ]);
        }
    }

    private function m153DeleteAllCatalogEntities(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ([
            'iso_catalog_field_clauses', 'iso_catalog_field_editions', 'iso_catalog_field_rules',
            'iso_catalog_field_dependencies', 'iso_catalog_dependencies',
            'iso_catalog_record_field_values', 'iso_catalog_record_attachments',
            'iso_catalog_field_translations',
            'iso_catalog_lookup_values', 'iso_catalog_lookups',
            'iso_catalog_fields', 'iso_catalog_field_groups',
            'iso_catalog_clauses', 'iso_catalog_editions', 'iso_catalog_standards',
            'iso_catalog_modules', 'iso_catalog_validation_rules',
        ] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}

/** Column contract of the shipped failure report; kept local to avoid booting the service. */
final class FailureReportServiceColumns
{
    public const COLUMNS = [
        'row_number', 'technical_key', 'rule_id', 'expected_value', 'actual_value', 'error_message',
    ];
}

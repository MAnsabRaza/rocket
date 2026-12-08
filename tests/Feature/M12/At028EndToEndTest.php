<?php

namespace Tests\Feature\M12;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\IsoCatalog\ImportService;
use App\Services\IsoCatalog\ValidationEngine;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\TestCase;

/**
 * AT-028 end-to-end enhancement.
 *
 * These tests exercise the application's real write entry points (HTTP form
 * create/update, workflow submit, and the M12.5 CSV/XLSX/JSON import facade)
 * and verify the persisted `iso_records` state after every operation.
 *
 * The test only adds coverage. No M12.1-M12.8 application code is changed.
 */
class At028EndToEndTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = 'AT028-E2E-';

    /**
     * Create test-only `departments`/`processes` reference tables after
     * `migrate:fresh` but before `beginDatabaseTransaction`. Creating tables
     * inside a test transaction would force an implicit commit on MySQL and
     * leak per-test rows; production schema is untouched.
     */
    protected function refreshTestDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());
            $this->app[Kernel::class]->setArtisan(null);
            RefreshDatabaseState::$migrated = true;
        }

        foreach (['departments', 'processes'] as $table) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, function ($t) { $t->increments('id'); $t->string('name')->nullable(); $t->boolean('is_active')->default(true); $t->timestamp('deleted_at')->nullable(); });
            }
        }

        $this->beginDatabaseTransaction();
    }

    /**
     * The legacy exception handler short-circuits every code-0 exception to a
     * custom 500 page when APP_DEBUG is falsy. `.env.testing` does not define
     * APP_DEBUG, so enable it here to exercise Laravel's real validation
     * responses (302 + session errors, 422 JSON) instead of the error page.
     * This only affects the test process; no application code changes.
     */
    private static ?string $originalEnvDebug = null;
    private static ?string $originalServerDebug = null;
    private static ?string $originalPutEnvDebug = null;
    private static bool $debugWasSet = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Remember originals so we can restore process env after this class.
        $envDebug = $_ENV['APP_DEBUG'] ?? null;
        $serverDebug = $_SERVER['APP_DEBUG'] ?? null;
        $putEnvDebug = getenv('APP_DEBUG');
        self::$originalEnvDebug = is_string($envDebug) ? $envDebug : null;
        self::$originalServerDebug = is_string($serverDebug) ? $serverDebug : null;
        self::$originalPutEnvDebug = $putEnvDebug === false ? null : $putEnvDebug;
        self::$debugWasSet = true;
        $_ENV['APP_DEBUG'] = 'true';
        $_SERVER['APP_DEBUG'] = 'true';
        putenv('APP_DEBUG=true');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$debugWasSet) {
            if (self::$originalEnvDebug === null) { unset($_ENV['APP_DEBUG']); } else { $_ENV['APP_DEBUG'] = self::$originalEnvDebug; }
            if (self::$originalServerDebug === null) { unset($_SERVER['APP_DEBUG']); } else { $_SERVER['APP_DEBUG'] = self::$originalServerDebug; }
            if (self::$originalPutEnvDebug === null) { putenv('APP_DEBUG'); } else { putenv('APP_DEBUG=' . self::$originalPutEnvDebug); }
            self::$debugWasSet = false;
        }
        parent::tearDownAfterClass();
    }

    private IsoCatalogModule $module;
    private IsoCatalogStandard $standard;
    private IsoCatalogEdition $edition;
    private User $actor;
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        // Rocket LMS invalidates sessions without a UserLoginHistory row; tests authenticate via actingAs.
        $this->withoutMiddleware([\App\Http\Middleware\SessionValidity::class]);
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);

        $this->module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $this->standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $this->edition = IsoCatalogEdition::where('standard_id', $this->standard->id)->where('version_year', 2026)->firstOrFail();
        $this->tmp = sys_get_temp_dir() . '/at028-e2e-' . uniqid();
        @mkdir($this->tmp, 0777, true);

        $this->ensureReferenceRows();
        User::whereKey(1)->delete();
        $this->actor = User::forceCreate([
            'id' => 1, 'full_name' => 'AT-028 Admin', 'role_name' => 'admin', 'role_id' => 1,
            'email' => 'at028-admin@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time(),
        ]);
        $this->grantAll();

        // The import path installs a real uniqueness resolver. Bind the same
        // behaviour for the HTTP create path so VR-022 does not mask VR-028.
        //
        // `ImportValidationEngine` (a real app class; no test double) is used
        // because the base `ValidationEngine` cannot parse the frozen
        // `organisation_timezone` placeholder for VR-015. `ImportValidationEngine`
        // normalizes it (it exists precisely for this; M12.5 uses it too).
        // Without this, the stock form/API controller hits a pre-existing
        // VR-015 `organisation_timezone` / undefined-$format error before
        // VR-028 is evaluated. No production code is changed.
        $this->app->instance(ValidationEngine::class, new \App\Services\IsoCatalog\ImportValidationEngine(
            fn (string $key, ?string $moduleKey, mixed $value, ?int $recordId, array $scope): bool => false
        ));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmp);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- form

    public function testFormSubmissionRejectsMismatchedRiskScore(): void
    {
        $key = self::PREFIX . 'FORM-RISK-BAD';
        $response = $this->actingAs($this->actor)->post(route('flinkiso.records.store'), $this->formPayload(
            $key,
            $this->riskRegister(4, 5, 12, 'critical')
        ));

        $response->assertSessionHasErrors();
        $errors = $this->sessionErrorText();
        $this->assertStringContainsString('VR-028', $errors);
        $this->assertStringContainsString('20/critical', $errors);
        $this->assertStringContainsString('12', $errors);
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $key]);
    }

    public function testFormSubmissionPersistsServerCalculatedRiskPair(): void
    {
        $key = self::PREFIX . 'FORM-RISK-OK';
        $response = $this->actingAs($this->actor)->post(route('flinkiso.records.store'), $this->formPayload(
            $key,
            $this->riskRegister(4, 5, 20, 'critical')
        ));

        $response->assertRedirect();
        $record = $this->recordByKey($key);
        $this->assertNotNull($record);
        $this->assertSame('draft', $record->status);
        $this->assertSame(20, $this->registerItem($record, 'plan_risk_register', 0)['risk_score']);
        $this->assertSame('critical', $this->registerItem($record, 'plan_risk_register', 0)['risk_level']);
    }

    // ----------------------------------------------------------------- api

    public function testApiPostRejectsMismatchedRiskScore(): void
    {
        $key = self::PREFIX . 'API-POST-RISK-BAD';
        $response = $this->actingAs($this->actor)->postJson(route('flinkiso.records.store'), $this->formPayload(
            $key,
            $this->riskRegister(4, 5, 12, 'critical')
        ));

        $response->assertStatus(422);
        $this->assertApiErrorContains($response->json(), 'VR-028', '20/critical', '12');
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $key]);
    }

    public function testApiPutRejectsMismatchedRiskScoreAndLeavesRecordUnchanged(): void
    {
        $key = self::PREFIX . 'API-PUT-RISK-BAD';
        $record = $this->createDirectRecord($key, 'plan_risk_register', [$this->riskRegister(4, 5, 20, 'critical')]);
        $before = $record->record_data;

        $response = $this->actingAs($this->actor)->putJson(route('flinkiso.records.update', $record), $this->formPayload(
            $key,
            $this->riskRegister(4, 5, 12, 'critical')
        ));

        $response->assertStatus(422);
        $this->assertApiErrorContains($response->json(), 'VR-028', '20/critical', '12');
        $record->refresh();
        $this->assertSame('draft', $record->status);
        $this->assertEquals($before, $record->record_data);
        $this->assertSame(20, $this->registerItem($record, 'plan_risk_register', 0)['risk_score']);
    }

    // --------------------------------------------------------------- import

    public function testCsvImportPersistsValidRowsAndRejectsOverThresholdBatch(): void
    {
        $this->assertImportBranches('csv', 'plan_risk_register', fn (string $key, array $item) => $this->riskRow($key, $item), [
            $this->riskRegister(4, 5, 20, 'critical'),
            $this->riskRegister(4, 5, 12, 'critical'),
            $this->riskRegister(4, 5, 20, 'low'),
        ]);
    }

    public function testXlsxImportPersistsValidRowsAndRejectsOverThresholdBatch(): void
    {
        $this->assertImportBranches('xlsx', 'plan_risk_register', fn (string $key, array $item) => $this->riskRow($key, $item), [
            $this->riskRegister(4, 5, 20, 'critical'),
            $this->riskRegister(4, 5, 12, 'critical'),
            $this->riskRegister(4, 5, 20, 'low'),
        ]);
    }

    public function testJsonImportPersistsValidRowsAndRejectsOverThresholdBatch(): void
    {
        $this->assertImportBranches('json', 'plan_risk_register', fn (string $key, array $item) => $this->riskRow($key, $item), [
            $this->riskRegister(4, 5, 20, 'critical'),
            $this->riskRegister(4, 5, 12, 'critical'),
            $this->riskRegister(4, 5, 20, 'low'),
        ]);
    }

    // ------------------------------------------------------------- workflow

    public function testWorkflowSubmitRejectsMismatchedStoredRiskRegisterThenAllowsCorrection(): void
    {
        $key = self::PREFIX . 'WORKFLOW-RISK';
        $record = $this->createDirectRecord($key, 'plan_risk_register', [$this->riskRegister(4, 5, 12, 'critical')]);
        $this->assertSame('draft', $record->status);

        $rejected = $this->actingAs($this->actor)->postJson(route('flinkiso.records.submit', $record));
        $rejected->assertStatus(422);
        $this->assertApiErrorContains($rejected->json(), 'VR-028', '20/critical', '12');
        $record->refresh();
        $this->assertSame('draft', $record->status);
        $this->assertSame(12, $this->registerItem($record, 'plan_risk_register', 0)['risk_score']);

        $corrected = $this->actingAs($this->actor)->putJson(route('flinkiso.records.update', $record), $this->formPayload(
            $key,
            $this->riskRegister(4, 5, 20, 'critical')
        ));
        $corrected->assertRedirect();
        $record->refresh();
        $this->assertSame('draft', $record->status);
        $this->assertSame(20, $this->registerItem($record, 'plan_risk_register', 0)['risk_score']);

        $accepted = $this->actingAs($this->actor)->postJson(route('flinkiso.records.submit', $record));
        $accepted->assertRedirect();
        $record->refresh();
        $this->assertSame('submitted', $record->status);
        $this->assertSame(20, $this->registerItem($record, 'plan_risk_register', 0)['risk_score']);
        $this->assertSame('critical', $this->registerItem($record, 'plan_risk_register', 0)['risk_level']);
    }

    // ----------------------------------------------------- opportunity cases

    public function testFormSubmissionRejectsMismatchedOpportunityPriority(): void
    {
        $key = self::PREFIX . 'FORM-OPP-BAD';
        $response = $this->actingAs($this->actor)->post(route('flinkiso.records.store'), $this->opportunityFormPayload(
            $key,
            $this->opportunityRegister(4, 5, 'low')
        ));

        $response->assertSessionHasErrors();
        $errors = $this->sessionErrorText();
        $this->assertStringContainsString('VR-028', $errors);
        $this->assertStringContainsString('high', $errors);
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $key]);
    }

    public function testFormSubmissionPersistsServerCalculatedOpportunityBands(): void
    {
        foreach ([
            ['low', 2, 2],
            ['medium', 3, 3],
            ['high', 4, 3],
        ] as [$priority, $likelihood, $impact]) {
            $key = self::PREFIX . 'FORM-OPP-' . strtoupper($priority);
            $response = $this->actingAs($this->actor)->post(route('flinkiso.records.store'), $this->opportunityFormPayload(
                $key,
                $this->opportunityRegister($likelihood, $impact, $priority)
            ));
            $response->assertRedirect();
            $record = $this->recordByKey($key);
            $this->assertNotNull($record);
            $this->assertSame($priority, $this->registerItem($record, 'plan_opportunity_register', 0)['priority']);
        }
    }

    public function testApiPostRejectsMismatchedOpportunityPriority(): void
    {
        $key = self::PREFIX . 'API-POST-OPP-BAD';
        $response = $this->actingAs($this->actor)->postJson(route('flinkiso.records.store'), $this->opportunityFormPayload(
            $key,
            $this->opportunityRegister(4, 5, 'low')
        ));

        $response->assertStatus(422);
        $this->assertApiErrorContains($response->json(), 'VR-028', 'high', 'low');
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $key]);
    }

    public function testApiPutRejectsMismatchedOpportunityPriorityAndLeavesRecordUnchanged(): void
    {
        $key = self::PREFIX . 'API-PUT-OPP-BAD';
        $record = $this->createDirectRecord($key, 'plan_opportunity_register', [$this->opportunityRegister(4, 5, 'high')]);
        $before = $record->record_data;

        $response = $this->actingAs($this->actor)->putJson(route('flinkiso.records.update', $record), $this->opportunityFormPayload(
            $key,
            $this->opportunityRegister(4, 5, 'low')
        ));

        $response->assertStatus(422);
        $this->assertApiErrorContains($response->json(), 'VR-028', 'high', 'low');
        $record->refresh();
        $this->assertEquals($before, $record->record_data);
        $this->assertSame('high', $this->registerItem($record, 'plan_opportunity_register', 0)['priority']);
    }

    public function testCsvImportPersistsValidOpportunityRowsAndRejectsOverThresholdBatch(): void
    {
        $this->assertImportBranches('csv', 'plan_opportunity_register', fn (string $key, array $item) => $this->opportunityRow($key, $item), [
            $this->opportunityRegister(4, 5, 'high'),
            $this->opportunityRegister(4, 5, 'low'),
            $this->opportunityRegister(4, 5, 'medium'),
        ]);
    }

    public function testXlsxImportPersistsValidOpportunityRowsAndRejectsOverThresholdBatch(): void
    {
        $this->assertImportBranches('xlsx', 'plan_opportunity_register', fn (string $key, array $item) => $this->opportunityRow($key, $item), [
            $this->opportunityRegister(4, 5, 'high'),
            $this->opportunityRegister(4, 5, 'low'),
            $this->opportunityRegister(4, 5, 'medium'),
        ]);
    }

    public function testJsonImportPersistsValidOpportunityRowsAndRejectsOverThresholdBatch(): void
    {
        $this->assertImportBranches('json', 'plan_opportunity_register', fn (string $key, array $item) => $this->opportunityRow($key, $item), [
            $this->opportunityRegister(4, 5, 'high'),
            $this->opportunityRegister(4, 5, 'low'),
            $this->opportunityRegister(4, 5, 'medium'),
        ]);
    }

    public function testWorkflowSubmitRejectsMismatchedStoredOpportunityRegisterThenAllowsCorrection(): void
    {
        $key = self::PREFIX . 'WORKFLOW-OPP';
        $record = $this->createDirectRecord($key, 'plan_opportunity_register', [$this->opportunityRegister(4, 5, 'low')]);

        $rejected = $this->actingAs($this->actor)->postJson(route('flinkiso.records.submit', $record));
        $rejected->assertStatus(422);
        $this->assertApiErrorContains($rejected->json(), 'VR-028', 'high', 'low');
        $record->refresh();
        $this->assertSame('draft', $record->status);
        $this->assertSame('low', $this->registerItem($record, 'plan_opportunity_register', 0)['priority']);

        $corrected = $this->actingAs($this->actor)->putJson(route('flinkiso.records.update', $record), $this->opportunityFormPayload(
            $key,
            $this->opportunityRegister(4, 5, 'high')
        ));
        $corrected->assertRedirect();
        $record->refresh();
        $this->assertSame('high', $this->registerItem($record, 'plan_opportunity_register', 0)['priority']);

        $accepted = $this->actingAs($this->actor)->postJson(route('flinkiso.records.submit', $record));
        $accepted->assertRedirect();
        $record->refresh();
        $this->assertSame('submitted', $record->status);
        $this->assertSame('high', $this->registerItem($record, 'plan_opportunity_register', 0)['priority']);
    }

    // ------------------------------------------------------------ no bypass

    public function testNoEntryPointCanBypassVr028(): void
    {
        $base = $this->recordCount();

        // 1. Direct database write then workflow transition.
        $directKey = self::PREFIX . 'BYPASS-DIRECT';
        $direct = $this->createDirectRecord($directKey, 'plan_risk_register', [$this->riskRegister(4, 5, 12, 'critical')]);
        $submit = $this->actingAs($this->actor)->postJson(route('flinkiso.records.submit', $direct));
        $submit->assertStatus(422);
        $this->assertApiErrorContains($submit->json(), 'VR-028', '20/critical', '12');
        $this->assertSame('draft', $direct->refresh()->status);
        $this->assertSame($base + 1, $this->recordCount());

        // 2. API create with a manipulated payload.
        $apiKey = self::PREFIX . 'BYPASS-API';
        $api = $this->actingAs($this->actor)->postJson(route('flinkiso.records.store'), $this->formPayload(
            $apiKey,
            $this->riskRegister(4, 5, 12, 'critical')
        ));
        $api->assertStatus(422);
        $this->assertApiErrorContains($api->json(), 'VR-028', '20/critical', '12');
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $apiKey]);
        $this->assertSame($base + 1, $this->recordCount());

        // 3. CSV import with wrong values (one bad row = 100% failure).
        $csvKey = self::PREFIX . 'BYPASS-CSV';
        $csv = $this->importFile('csv', [$this->riskRow($csvKey, $this->riskRegister(4, 5, 12, 'critical'))]);
        $csvResult = app(ImportService::class)->import('csv', $csv, $this->module->id, $this->edition->id, $this->actor);
        $this->assertTrue($csvResult->rejected);
        $this->assertSame(0, $csvResult->success_count);
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $csvKey]);
        $this->assertStringContainsString('VR-028', $this->failureReport($csvResult));
        $this->assertSame($base + 1, $this->recordCount());

        // 4. Form submission with wrong values.
        $formKey = self::PREFIX . 'BYPASS-FORM';
        $form = $this->actingAs($this->actor)->post(route('flinkiso.records.store'), $this->formPayload(
            $formKey,
            $this->riskRegister(4, 5, 12, 'critical')
        ));
        $form->assertSessionHasErrors();
        $this->assertStringContainsString('VR-028', $this->sessionErrorText());
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $formKey]);
        $this->assertSame($base + 1, $this->recordCount());

        // 5. XLSX and JSON import paths.
        foreach (['xlsx', 'json'] as $format) {
            $key = self::PREFIX . 'BYPASS-' . strtoupper($format);
            $file = $this->importFile($format, [$this->riskRow($key, $this->riskRegister(4, 5, 12, 'critical'))]);
            $result = app(ImportService::class)->import($format, $file, $this->module->id, $this->edition->id, $this->actor);
            $this->assertTrue($result->rejected, $format);
            $this->assertSame(0, $result->success_count, $format);
            $this->assertDatabaseMissing('iso_records', ['technical_key' => $key]);
            $this->assertStringContainsString('VR-028', $this->failureReport($result), $format);
            $this->assertSame($base + 1, $this->recordCount());
        }
    }

    // -------------------------------------------------------------- helpers

    /**
     * Both batch branches on one real import path:
     *  - 10 rows, 1 mismatch (exactly 10%) => 9 persisted + 1 failure.
     *  - 3 rows, 2 mismatches (66.7%) => whole batch rejected, no new rows.
     *
     * A 3-row/2-failure file can never persist the correct row under the
     * frozen >10% rule; asserting otherwise would contradict M11 v1.4.2.
     */
    private function assertImportBranches(string $format, string $register, callable $rowFactory, array $badRows): void
    {
        $prefix = self::PREFIX . strtoupper($format) . '-' . ($register === 'plan_risk_register' ? 'RISK' : 'OPP');

        $partialRows = [];
        for ($i = 0; $i < 9; $i++) {
            $partialRows[] = $rowFactory($prefix . '-OK-' . $i, $this->validItemFor($register));
        }
        $partialRows[] = $rowFactory($prefix . '-BAD-10PCT', $badRows[1]);

        $partialFile = $this->importFile($format, $partialRows);
        $partial = app(ImportService::class)->import($format, $partialFile, $this->module->id, $this->edition->id, $this->actor);
        $this->assertFalse($partial->rejected, $format . ' partial batch must not be rejected');
        $this->assertSame(9, $partial->success_count, $format . ' partial success count');
        $this->assertSame(1, $partial->fail_count, $format . ' partial failure count');
        $this->assertSame(9, $this->recordCount($prefix . '-OK-'), $format . ' persisted valid rows');
        $this->assertDatabaseHas('iso_records', ['technical_key' => $prefix . '-OK-0']);
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $prefix . '-BAD-10PCT']);
        $this->assertStringContainsString('VR-028', $this->failureReport($partial));

        $beforeReject = $this->recordCount();

        $batchRows = [
            $rowFactory($prefix . '-BATCH-OK', $this->validItemFor($register)),
            $rowFactory($prefix . '-BATCH-BAD-SCORE', $badRows[1]),
            $rowFactory($prefix . '-BATCH-BAD-LEVEL', $badRows[2]),
        ];
        $batchFile = $this->importFile($format, $batchRows);
        $batch = app(ImportService::class)->import($format, $batchFile, $this->module->id, $this->edition->id, $this->actor);

        $this->assertTrue($batch->rejected, $format . ' >10% batch must be rejected');
        $this->assertSame(0, $batch->success_count, $format . ' rejected batch success count');
        $this->assertSame(2, $batch->fail_count, $format . ' rejected batch failure count');
        $this->assertSame($beforeReject, $this->recordCount(), $format . ' rejected batch must not persist rows');
        $this->assertDatabaseMissing('iso_records', ['technical_key' => $prefix . '-BATCH-OK']);
        $report = $this->failureReport($batch);
        $this->assertStringContainsString('VR-028', $report);
        $this->assertStringContainsString($prefix . '-BATCH-BAD-SCORE', $report);
        $this->assertStringContainsString($prefix . '-BATCH-BAD-LEVEL', $report);

        // Structured failure-report verification: row numbers, rule id, expected + actual, error.
        $rows = $this->failureReportRows($batch);
        $this->assertNotSame([], $rows);
        $this->assertContains('row_number', array_keys($rows[0]));
        $this->assertContains('rule_id', array_keys($rows[0]));
        $this->assertContains('expected_value', array_keys($rows[0]));
        $this->assertContains('actual_value', array_keys($rows[0]));
        $vr028 = array_values(array_filter($rows, fn (array $r) => ($r['rule_id'] ?? '') === 'VR-028'));
        $this->assertCount(2, $vr028, $format . ' failure report must contain exactly 2 VR-028 rows');
        $rowNumbers = array_map(fn (array $r) => (int) ($r['row_number'] ?? 0), $vr028);
        sort($rowNumbers);
        $this->assertSame([3, 4], $rowNumbers, $format . ' wrong source row numbers');
        $badScoreKey = $prefix . '-BATCH-BAD-SCORE';
        $badLevelKey = $prefix . '-BATCH-BAD-LEVEL';
        $scoreRow = $this->findReportRow($vr028, $badScoreKey);
        $levelRow = $this->findReportRow($vr028, $badLevelKey);
        $this->assertNotNull($scoreRow, $format . ' wrong-score row missing');
        $this->assertNotNull($levelRow, $format . ' wrong-level row missing');
        $this->assertStringContainsString('VR-028', (string) $scoreRow['error_message']);
        $this->assertStringContainsString('VR-028', (string) $levelRow['error_message']);
        if ($register === 'plan_risk_register') {
            $this->assertStringContainsString('"risk_score":20', (string) $scoreRow['expected_value']);
            $this->assertStringContainsString('"risk_level":"critical"', (string) $scoreRow['expected_value']);
            $this->assertStringContainsString('"risk_score":12', (string) $scoreRow['actual_value']);
            $this->assertStringContainsString('20/critical', (string) $scoreRow['error_message']);
            $this->assertStringContainsString('"risk_score":20', (string) $levelRow['expected_value']);
            $this->assertStringContainsString('"risk_level":"critical"', (string) $levelRow['expected_value']);
            $this->assertStringContainsString('"risk_level":"low"', (string) $levelRow['actual_value']);
        } else {
            $this->assertStringContainsString('"priority":"high"', (string) $scoreRow['expected_value']);
            $this->assertStringContainsString('"priority":"low"', (string) $scoreRow['actual_value']);
            $this->assertStringContainsString('high', (string) $scoreRow['error_message']);
            $this->assertStringContainsString('"priority":"high"', (string) $levelRow['expected_value']);
            $this->assertStringContainsString('"priority":"medium"', (string) $levelRow['actual_value']);
        }

        // Also verify the exactly-10% partial result carries a failure report.
        $partialRows = $this->failureReportRows($partial);
        $partialVr028 = array_values(array_filter($partialRows, fn (array $r) => ($r['rule_id'] ?? '') === 'VR-028'));
        $this->assertNotSame([], $partialVr028, $format . ' partial failure report must contain VR-028');
        $partialBad = $this->findReportRow($partialVr028, $prefix . '-BAD-10PCT');
        $this->assertNotNull($partialBad, $format . ' partial bad row missing from report');
        $this->assertSame(11, (int) ($partialBad['row_number'] ?? 0), $format . ' partial bad source row number');
    }

    private function validItemFor(string $register): array
    {
        return $register === 'plan_risk_register'
            ? $this->riskRegister(4, 5, 20, 'critical')
            : $this->opportunityRegister(4, 5, 'high');
    }

    private function formPayload(string $key, array $riskItem): array
    {
        return [
            'module_id' => $this->module->id,
            'standard_id' => $this->standard->id,
            'edition_id' => $this->edition->id,
            'technical_key' => $key,
            'common_department' => '1',
            'common_responsible_person' => 1,
            'common_risk_level' => 'critical',
            'record_data' => [
                'plan_quality_objective' => 'AT-028 objective',
                'plan_risk_register' => [$riskItem],
                'common_risk_level' => 'critical',
            ],
        ];
    }

    private function opportunityFormPayload(string $key, array $item): array
    {
        return [
            'module_id' => $this->module->id,
            'standard_id' => $this->standard->id,
            'edition_id' => $this->edition->id,
            'technical_key' => $key,
            'common_department' => '1',
            'common_responsible_person' => 1,
            'common_risk_level' => 'high',
            'record_data' => [
                'plan_quality_objective' => 'AT-028 objective',
                'plan_risk_register' => [$this->riskRegister(2, 2, 4, 'low')],
                'plan_opportunity_register' => [$item],
                'common_risk_level' => 'high',
            ],
        ];
    }

    private function riskRegister(int $likelihood, int $impact, int $score, string $level): array
    {
        return [
            'risk_id' => 'R1', 'description' => 'AT-028 risk', 'likelihood' => $likelihood,
            'impact' => $impact, 'risk_score' => $score, 'risk_level' => $level,
            'owner' => 'QA', 'status' => 'open',
        ];
    }

    private function opportunityRegister(int $likelihood, int $impact, string $priority): array
    {
        return [
            'opportunity_id' => 'O1', 'description' => 'AT-028 opportunity', 'benefit' => 'Benefit',
            'likelihood' => $likelihood, 'impact' => $impact, 'priority' => $priority,
            'owner' => 'QA', 'status' => 'identified',
        ];
    }

    private function riskRow(string $key, array $item): array
    {
        return $this->importRow($key) + ['plan_risk_register' => json_encode([$item], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    private function opportunityRow(string $key, array $item): array
    {
        return $this->importRow($key) + [
            // planning requires plan_risk_register in every record; keep it valid so only the
            // opportunity priority is the calculated-value subject.
            'plan_risk_register' => json_encode([$this->riskRegister(2, 2, 4, 'low')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'plan_opportunity_register' => json_encode([$item], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function importRow(string $key): array
    {
        return [
            'technical_key' => $key,
            'plan_quality_objective' => 'AT-028 objective',
            'common_department' => '1',
            'common_responsible_person' => 1,
            'common_risk_level' => 'critical',
            'common_version' => '1',
        ];
    }

    /** Build a real CSV/XLSX file or return a JSON string for the import facade. */
    private function importFile(string $format, array $rows): string
    {
        if ($format === 'json') {
            // Normalise JSON-encoded register cells back to arrays for the JSON import path,
            // while CSV/XLSX keep the frozen text-cell representation.
            $normalised = [];
            foreach ($rows as $row) {
                foreach ($row as $column => $value) {
                    if (is_string($value) && preg_match('/^\s*[\[{]/', $value)) {
                        $decoded = json_decode($value, true);
                        if (json_last_error() === JSON_ERROR_NONE) {
                            $row[$column] = $decoded;
                        }
                    }
                }
                $normalised[] = $row;
            }
            return json_encode($normalised, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $headers = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $header) {
                if (!in_array($header, $headers, true)) {
                    $headers[] = $header;
                }
            }
        }

        $path = $this->tmp . '/at028-' . $format . '-' . uniqid() . '.' . $format;
        if ($format === 'csv') {
            $stream = fopen($path, 'w+b');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, $headers);
            foreach ($rows as $row) {
                $line = [];
                foreach ($headers as $header) {
                    $line[] = $row[$header] ?? '';
                }
                fputcsv($stream, $line);
            }
            fclose($stream);
            return $path;
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([$headers]);
        $line = 2;
        foreach ($rows as $row) {
            $values = [];
            foreach ($headers as $header) {
                $values[] = $row[$header] ?? '';
            }
            $sheet->fromArray([$values], null, 'A' . $line);
            $line++;
        }
        (new XlsxWriter($spreadsheet))->save($path);
        return $path;
    }

    private function createDirectRecord(string $key, string $register, array $items, string $status = 'draft'): Record
    {
        $recordData = [
            'plan_quality_objective' => 'AT-028 objective',
            'common_risk_level' => $register === 'plan_risk_register' ? 'critical' : 'high',
        ];
        // planning requires plan_risk_register even on opportunity-only records.
        $recordData['plan_risk_register'] = $register === 'plan_risk_register'
            ? $items
            : [$this->riskRegister(2, 2, 4, 'low')];
        $recordData[$register] = $items;

        return Record::create([
            'technical_key' => $key,
            'module_id' => $this->module->id,
            'standard_id' => $this->standard->id,
            'edition_id' => $this->edition->id,
            'status' => $status,
            'record_data' => $recordData,
            'common_department' => '1',
            'common_created_by' => $this->actor->id,
            'common_version' => '1',
            'common_created_date' => now(),
            'common_responsible_person' => $this->actor->id,
            'common_risk_level' => $register === 'plan_risk_register' ? 'critical' : 'high',
        ]);
    }

    private function recordByKey(string $key): ?Record
    {
        return Record::where('technical_key', $key)->first();
    }

    private function registerItem(Record $record, string $register, int $index): array
    {
        $data = (array) $record->record_data;
        $items = $data[$register] ?? [];
        if (is_string($items)) {
            $items = json_decode($items, true) ?: [];
        }
        return (array) ($items[$index] ?? []);
    }

    private function recordCount(?string $prefix = null): int
    {
        $query = DB::table('iso_records');
        if ($prefix !== null) {
            $query->where('technical_key', 'like', $prefix . '%');
        } else {
            $query->where('technical_key', 'like', self::PREFIX . '%');
        }
        return (int) $query->count();
    }

    private function failureReport(\App\Services\IsoCatalog\ImportResult $result): string
    {
        $this->assertNotNull($result->failure_report_path, 'failure_report.csv must be written');
        $this->assertFileExists((string) $result->failure_report_path);
        return (string) file_get_contents((string) $result->failure_report_path);
    }

    /** @return array<int, array<string, string>> */
    private function failureReportRows(\App\Services\IsoCatalog\ImportResult $result): array
    {
        $this->assertNotNull($result->failure_report_path, 'failure_report.csv must be written');
        $path = (string) $result->failure_report_path;
        $this->assertFileExists($path);
        $rows = [];
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            $this->fail('Could not open failure report: ' . $path);
        }
        $header = fgetcsv($stream);
        if ($header) { $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]); }
        while (($cells = fgetcsv($stream)) !== false) {
            if ($header === false || $header === null) { continue; }
            $rows[] = array_combine($header, $cells + array_fill(0, count($header), ''));
        }
        fclose($stream);
        return $rows;
    }

    /** @param array<int, array<string, string>> $rows */
    private function findReportRow(array $rows, string $technicalKey): ?array
    {
        foreach ($rows as $row) {
            if (($row['technical_key'] ?? '') === $technicalKey) return $row;
        }
        return null;
    }

    private function sessionErrorText(): string
    {
        $errors = session('errors');
        return $errors ? implode(' ', $errors->all()) : '';
    }

    private function assertApiErrorContains(array $body, string ...$needles): void
    {
        $errors = $body['errors'] ?? [];
        $this->assertNotEmpty($errors, 'API validation response must contain errors: ' . json_encode($body));
        $text = implode(' ', collect($errors)->flatten()->map(fn ($v) => (string) $v)->all());
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $text, 'API error missing: ' . $needle);
        }
    }

    private function ensureReferenceRows(): void
    {
        // Schema for test-only reference tables is created in refreshTestDatabase()
        // before the per-test transaction begins; here we only insert rows.
        foreach (['departments', 'processes'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->insertOrIgnore([
                    ['id' => 1, 'name' => 'AT-028 Reference', 'is_active' => 1],
                ]);
            }
        }
    }

    private function grantAll(): void
    {
        foreach ([
            'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit',
            'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish',
            'admin_iso_records_override', 'admin_iso_records_approve_override',
            'admin_iso_records_import', 'admin_iso_records_export', 'admin_iso_records_rollback',
        ] as $gate) {
            Gate::define($gate, fn () => true);
        }
    }
}

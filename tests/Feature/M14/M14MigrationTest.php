<?php

namespace Tests\Feature\M14;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Section;
use App\Services\IsoCatalog\FailedRecordReport;
use App\Services\IsoCatalog\LegacyDataClassifier;
use App\Services\IsoCatalog\MigrationDryRun;
use App\Services\IsoCatalog\MigrationMappingEngine;
use App\Services\IsoCatalog\MigrationReportWriter;
use App\Services\IsoCatalog\MigrationRollback;
use App\Services\IsoCatalog\PreMigrationBackup;
use App\User;
use Database\Seeders\FlinkISO\Auth\PermissionSeeder as AuthPermissionSeeder;
use Database\Seeders\FlinkISO\Auth\RolePermissionSeeder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * M14.1 acceptance tests (M1-M8).
 *
 * All tests run on the local test database (rocket_test). They never point at
 * production and never invoke a real mysqldump/mysql process; the backup and
 * rollback services are given deterministic test doubles.
 */
class M14MigrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $qualityManager;
    /** @var array<int, string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([\App\Http\Middleware\SessionValidity::class]);

        $this->app->instance(ExceptionHandler::class, new class($this->app) extends \App\Exceptions\Handler {
            public function render($request, \Throwable $e)
            {
                if ($request->expectsJson()) {
                    if ($e instanceof \Illuminate\Validation\ValidationException) {
                        return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], $e->status ?? 422);
                    }
                    if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
                        return response()->json(['message' => $e->getMessage() ?: 'This action is unauthorized.'], 403);
                    }
                    if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                        return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
                    }
                }

                return parent::render($request, $e);
            }
        });

        $this->seedAuthMatrix();
        $this->admin = $this->makeUser('admin');
        $this->qualityManager = $this->makeUser('quality_manager');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $directory) {
            File::deleteDirectory($directory);
        }
        parent::tearDown();
    }

    /** M1: classifier applies M11 §8.2 and the explicit M11 §8.4 decisions. */
    public function testM1LegacyDataClassifierClassifiesMockAndDatabaseRecords(): void
    {
        $classifier = app(LegacyDataClassifier::class);

        $records = [
            ['module' => 'iso_overlays', 'record_id' => 1, 'technical_key' => 'm8-staging-test', 'created_by' => 1,
                'assignments' => [['target_type' => 'department', 'target_ref' => 'd1', 'is_active' => true]],
                'generic_content' => false, 'empty_draft' => false],
            ['module' => 'iso_overlays', 'record_id' => 2, 'technical_key' => 'default_iso_pack', 'created_by' => null,
                'generic_content' => true, 'empty_draft' => false],
            ['module' => 'iso_overlays', 'record_id' => 3, 'technical_key' => 'iso9001_2015_company', 'created_by' => 1,
                'generic_content' => false, 'empty_draft' => true],
            ['module' => 'iso_overlay_versions', 'record_id' => 4, 'technical_key' => 'm8-staging-test v1',
                'base_key' => 'm8-staging-test', 'parent_category' => 'A', 'created_by' => 1],
            ['module' => 'iso_content_workflows', 'record_id' => 5, 'technical_key' => 'test-workflow',
                'created_by' => null, 'generic_content' => true],
            ['module' => 'iso_content_kpis', 'record_id' => 6, 'technical_key' => 'ops-kpi',
                'created_by' => 1, 'generic_content' => true],
            ['module' => 'iso_content_forms', 'record_id' => 7, 'technical_key' => 'training-form',
                'created_by' => null, 'generic_content' => true],
            ['module' => 'iso_content_risks', 'record_id' => 8, 'technical_key' => 'mystery-record',
                'created_by' => null, 'generic_content' => false],
        ];

        $report = $classifier->classifyRecords($records);
        $byKey = [];
        foreach ($report['records'] as $record) {
            $byKey[$record['technical_key']] = $record['category'];
        }

        $this->assertSame('A', $byKey['m8-staging-test'], 'M11 §8.4 explicitly classifies m8-staging-test as A.');
        $this->assertSame('C', $byKey['default_iso_pack']);
        $this->assertSame('D', $byKey['iso9001_2015_company']);
        $this->assertSame('A', $byKey['m8-staging-test v1'], 'Child versions inherit the parent classification.');
        $this->assertSame('A', $byKey['test-workflow']);
        $this->assertSame('C', $byKey['ops-kpi']);
        $this->assertSame('B', $byKey['training-form']);
        $this->assertSame('D', $byKey['mystery-record']);

        $this->assertSame(8, $report['total_records']);
        $this->assertSame(3, $report['categories']['A']);
        $this->assertSame(1, $report['categories']['B']);
        $this->assertSame(2, $report['categories']['C']);
        $this->assertSame(2, $report['categories']['D']);
        $this->assertTrue($report['read_only']);

        // The database path reads the same records without writing. Clear the
        // creator on the test overlay so the test-like key is the only evidence.
        $ids = $this->seedLegacyRows('test-classifier-overlay', false);
        DB::table('iso_overlays')->where('id', $ids['overlay'])->update(['created_by' => null]);
        DB::table('iso_overlay_versions')->where('id', $ids['version'])->update(['created_by' => null]);
        $dbReport = $classifier->classify();
        $this->assertTrue($dbReport['read_only']);
        $this->assertGreaterThanOrEqual(4, $dbReport['total_records']);
        $this->assertSame('A', collect($dbReport['records'])->firstWhere('technical_key', 'test-classifier-overlay')['category']);
        $this->assertSame(1, DB::table('iso_overlays')->count());
        $this->assertSame(1, DB::table('iso_overlay_versions')->count());
        $this->assertSame(1, DB::table('iso_overlay_items')->count());
    }

    /** M2: all 15 M11 §10.2 mappings and the target schema validation. */
    public function testM2MappingEngineCoversAllFifteenDefaultMappings(): void
    {
        $engine = new MigrationMappingEngine();
        $mappings = $engine->loadMappings();

        $this->assertCount(15, $mappings, 'M11 §10.2 defines exactly 15 merged mappings.');
        $this->assertSame([
            'qms_doc_version', 'qms_doc_created_date', 'qms_doc_effective_date', 'qms_doc_expiry_date',
            'qms_doc_review_date', 'qms_doc_owner', 'qms_doc_status', 'qms_doc_approval_state',
            'lead_policy_approval_date', 'res_resource_owner', 'res_resource_review_date',
            'ops_process_owner', 'ca_responsible_person', 'ca_due_date', 'env_aspect_review_date',
        ], array_keys($mappings));

        $samples = [
            'qms_doc_version' => '2.1',
            'qms_doc_created_date' => '2026-01-02',
            'qms_doc_effective_date' => '2026-01-03',
            'qms_doc_expiry_date' => '2027-01-03',
            'qms_doc_review_date' => '2026-06-03',
            'qms_doc_owner' => 'quality@example.com',
            'qms_doc_status' => 'approved',
            'qms_doc_approval_state' => 'approved',
            'lead_policy_approval_date' => '2026-02-04',
            'res_resource_owner' => 'owner@example.com',
            'res_resource_review_date' => '2026-07-04',
            'ops_process_owner' => 'process@example.com',
            'ca_responsible_person' => 'capa@example.com',
            'ca_due_date' => '2026-08-05',
            'env_aspect_review_date' => '2026-09-06',
        ];

        foreach ($samples as $source => $value) {
            $legacy = [$source => $value];
            if ($source === 'qms_doc_approval_state') {
                $legacy['qms_doc_approved_by'] = 'approver@example.com';
                $legacy['qms_doc_approval_date'] = '2026-02-05';
            }
            $mapped = $engine->mapRecord($legacy);
            foreach ($engine->targetsFor($source) as $target) {
                $this->assertArrayHasKey($target, $mapped, "{$source} must map to {$target}");
            }
            $this->assertTrue($engine->validateMapping($mapped), "Mapped record for {$source} must validate.");
        }

        $approval = $engine->mapRecord([
            'qms_doc_approval_state' => 'approved',
            'qms_doc_approved_by' => 'approver@example.com',
            'qms_doc_approval_date' => '2026-02-05',
        ]);
        $this->assertSame('approved', $approval['common_status']);
        $this->assertSame('approver@example.com', $approval['common_approved_by']);
        $this->assertSame('2026-02-05', $approval['common_approval_date']);

        $this->assertSame('archived', $engine->mapRecord(['qms_doc_status' => 'obsolete'])['common_status']);
        $this->assertSame('2026-12-31', $engine->mapRecord(['qms_doc_created_date' => '31/12/2026'])['common_created_date']);

        $invalidDate = $engine->validateMappingDetailed($engine->mapRecord(['qms_doc_created_date' => 'not-a-date']));
        $this->assertSame('invalid_date', $invalidDate[0]['code']);

        $invalidStatus = $engine->validateMappingDetailed($engine->mapRecord(['qms_doc_status' => 'definitely-not-a-status']));
        $this->assertSame('invalid_status', $invalidStatus[0]['code']);

        $unknown = $engine->validateMappingDetailed(['common_made_up' => 'x']);
        $this->assertSame('unknown_target_field', $unknown[0]['code']);
    }

    /** M3: dry-run reports what would migrate/fail and writes no rows. */
    public function testM3DryRunSimulatesWithoutWriting(): void
    {
        $this->seedLegacyRows('test-dry-run-overlay', false);
        $before = $this->snapshotLegacyTables();

        $writer = new MigrationReportWriter($this->tempDir('m14_dry'));
        $engine = new MigrationMappingEngine();
        $dryRun = new MigrationDryRun($engine, new FailedRecordReport($writer), $writer);

        $records = [
            [
                'id' => 1, 'technical_key' => 'DOC-1', 'qms_doc_version' => '1.0',
                'qms_doc_status' => 'approved', 'qms_doc_owner' => 'quality@example.com',
                'qms_doc_created_date' => '2026-01-01', 'qms_doc_approval_state' => 'approved',
                'qms_doc_approved_by' => 'approver@example.com', 'qms_doc_approval_date' => '2026-01-02',
            ],
            ['id' => 2, 'technical_key' => 'DOC-2', 'qms_doc_created_date' => 'not-a-date'],
            ['id' => null, 'technical_key' => null],
        ];

        $result = $dryRun->run($records);

        $this->assertTrue($result['dry_run']);
        $this->assertTrue($result['read_only']);
        $this->assertSame(3, $result['total_records']);
        $this->assertSame(1, $result['would_migrate']);
        $this->assertSame(2, $result['would_fail']);
        $this->assertCount(2, $result['failures']);
        $this->assertSame(1, $result['field_mappings']['qms_doc_version']);
        $this->assertArrayHasKey('common_version', $result['target_fields']);
        $this->assertGreaterThan(0, $result['estimated_seconds']);

        $this->assertSame($before, $this->snapshotLegacyTables(), 'Dry-run must not change any legacy row.');

        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $path = $dryRun->export($result, $format);
            $this->assertFileExists($path);
            $this->assertGreaterThan(0, filesize($path));
        }
    }

    /** M4: every failure names the record, key, reason and suggested fix. */
    public function testM4FailedRecordReportExportsAllRequiredFields(): void
    {
        $writer = new MigrationReportWriter($this->tempDir('m14_failed'));
        $report = new FailedRecordReport($writer);

        $failed = [
            ['record_id' => 2, 'technical_key' => 'DOC-2', 'failure_code' => 'invalid_date',
                'failure_field' => 'common_created_date', 'failure_reason' => 'The field common_created_date must be a valid date.'],
            ['record_id' => 3, 'technical_key' => 'DOC-3', 'failure_code' => 'missing_record_key',
                'failure_field' => '', 'failure_reason' => 'The record has neither an id nor a technical_key.'],
        ];

        $rows = $report->rows($failed);
        $this->assertCount(2, $rows);
        $this->assertSame('DOC-2', $rows[0]['technical_key']);
        $this->assertSame('invalid_date', $rows[0]['failure_code']);
        $this->assertNotSame('', $rows[0]['suggested_fix']);
        $this->assertStringContainsString('YYYY-MM-DD', $rows[0]['suggested_fix']);

        $csv = $report->generate($failed);
        $this->assertStringContainsString('technical_key', $csv);
        $this->assertStringContainsString('DOC-2', $csv);
        $this->assertStringContainsString('suggested_fix', $csv);
        $this->assertStringContainsString('missing_record_key', $csv);

        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $path = $report->export($failed, $format);
            $this->assertFileExists($path);
            $this->assertGreaterThan(0, filesize($path));
        }
    }

    /** M5: backup creates a non-empty dump and a matching SHA-256 sidecar. */
    public function testM5PreMigrationBackupCreatesFileAndChecksum(): void
    {
        $directory = $this->tempDir('m14_backup');
        $backup = new PreMigrationBackup(fn () => $this->backupSql(), $directory);

        $path = $backup->backup('rocket_test');

        $this->assertFileExists($path);
        $this->assertGreaterThan(0, filesize($path));
        $this->assertFileExists($path . '.sha256');
        $this->assertTrue($backup->verify($path));
        $this->assertSame(hash('sha256', (string) file_get_contents($path)), $backup->checksum($path));
        $this->assertStringContainsString('-- Dump completed', (string) file_get_contents($path));
        $this->assertCount(1, $backup->listBackups());

        file_put_contents($path, "\n-- tampered", FILE_APPEND);
        $this->assertFalse($backup->verify($path));

        try {
            $backup->backupFromSql('rocket_test', '');
            $this->fail('An empty backup must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('empty', strtolower($e->getMessage()));
        }
    }

    /** M6: rollback is dry-run first, requires confirmation and verifies tables. */
    public function testM6RollbackRequiresVerifiedBackupAndConfirmation(): void
    {
        $directory = $this->tempDir('m14_rollback');
        $backup = new PreMigrationBackup(fn () => $this->backupSql(), $directory);
        $path = $backup->backup('rocket_test');

        $called = null;
        $rollback = new MigrationRollback(function (string $file) use (&$called) {
            $called = $file;
        }, $backup);

        $dry = $rollback->dryRun($path);
        $this->assertTrue($dry['exists']);
        $this->assertTrue($dry['checksum_verified']);
        $this->assertGreaterThanOrEqual(count($rollback->requiredTables()), $dry['table_count']);
        $this->assertTrue($dry['would_restore']);
        $this->assertSame([], $dry['warnings']);

        $script = $rollback->generateScript($path);
        $this->assertFileExists($script);
        $this->assertStringContainsString('SOURCE', (string) file_get_contents($script));

        try {
            $rollback->rollback($path);
            $this->fail('Rollback without confirmation must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('confirmation', strtolower($e->getMessage()));
        }

        $this->assertTrue($rollback->rollback($path, true));
        $this->assertSame(realpath($path), $called);
        $this->assertTrue($rollback->verify());

        file_put_contents($path, "\n-- tampered", FILE_APPEND);
        $tampered = $rollback->dryRun($path);
        $this->assertFalse($tampered['checksum_verified']);
        $this->assertFalse($tampered['would_restore']);
    }

    /** M7: the admin UI is gated, shows classification and exposes the tools. */
    public function testM7AdminUiIsPermissionGatedAndRunsTools(): void
    {
        $this->seedLegacyRows('test-ui-overlay', false);

        $this->assertTrue(app('router')->getRoutes()->getByName('iso-catalog.migration.index') !== null);
        $this->assertContains(
            'can:admin_iso_catalog_migrate',
            app('router')->getRoutes()->getByName('iso-catalog.migration.index')->gatherMiddleware()
        );

        $this->actingAs($this->admin)
            ->get(route('iso-catalog.migration.index'))
            ->assertOk()
            ->assertSee('M14.1 Legacy Data Migration Utilities')
            ->assertSee('test-ui-overlay');

        $this->actingAs($this->qualityManager)
            ->getJson(route('iso-catalog.migration.index'))
            ->assertForbidden();

        $payload = json_encode([[
            'id' => 1, 'technical_key' => 'DOC-UI-1', 'qms_doc_version' => '1.0',
            'qms_doc_status' => 'approved', 'qms_doc_created_date' => '2026-01-01',
        ]]);
        $this->actingAs($this->admin)
            ->postJson(route('iso-catalog.migration.dry-run'), ['records' => $payload])
            ->assertOk()
            ->assertJsonPath('would_migrate', 1)
            ->assertJsonPath('would_fail', 0);

        $directory = $this->tempDir('m14_ui_backup');
        $backup = new PreMigrationBackup(fn () => $this->backupSql(), $directory);
        $this->app->instance(PreMigrationBackup::class, $backup);

        $this->actingAs($this->admin)
            ->postJson(route('iso-catalog.migration.backup'), [])
            ->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonStructure(['path', 'size', 'checksum', 'verified']);

        $backupPath = $backup->backup('rocket_test');
        $rollback = new MigrationRollback(fn () => true, $backup);
        $this->app->instance(MigrationRollback::class, $rollback);

        $this->actingAs($this->admin)
            ->postJson(route('iso-catalog.migration.rollback'), [
                'backup_file' => basename($backupPath),
                'confirm' => 'ROLLBACK',
            ])
            ->assertOk()
            ->assertJsonPath('rolled_back', true)
            ->assertJsonPath('verified', true);
    }

    /** M8: classification, dry-run, failed-report and backup never migrate/archive/delete. */
    public function testM8NoActualMigrationOccurs(): void
    {
        $this->seedLegacyRows('test-no-migration-overlay', true);
        $before = $this->snapshotLegacyTables();
        $auditBefore = DB::table('iso_overlay_audit_log')->count();

        app(LegacyDataClassifier::class)->classify();
        app(MigrationDryRun::class)->run([
            ['id' => 1, 'technical_key' => 'DOC-1', 'qms_doc_version' => '1.0', 'qms_doc_created_date' => '2026-01-01'],
        ]);
        (new FailedRecordReport())->generate([
            ['record_id' => 9, 'technical_key' => 'DOC-9', 'failure_code' => 'invalid_date', 'failure_reason' => 'bad date'],
        ]);
        (new PreMigrationBackup(fn () => $this->backupSql(), $this->tempDir('m14_no_migration')))->backup('rocket_test');

        $this->assertSame($before, $this->snapshotLegacyTables(), 'No legacy record may be migrated, archived or deleted.');
        $this->assertSame($auditBefore, DB::table('iso_overlay_audit_log')->count());
        $this->assertSame(1, DB::table('iso_overlays')->where('code', 'test-no-migration-overlay')->where('is_active', 1)->count());
        $this->assertSame(1, DB::table('iso_overlay_versions')->where('status', 'published')->count());
        $this->assertSame(1, DB::table('iso_overlay_assignments')->where('is_active', 1)->count());
    }

    private function seedAuthMatrix(): void
    {
        foreach (['admin' => true, 'quality_manager' => false, 'auditor' => false, 'process_owner' => false] as $name => $isAdmin) {
            Role::updateOrCreate(['name' => $name], ['is_admin' => $isAdmin, 'created_at' => time()]);
        }

        $this->seed(AuthPermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        foreach (AuthPermissionSeeder::names() as $name) {
            Gate::define($name, fn ($user) => $user->hasPermission($name));
        }
        Cache::forget('sections');
    }

    private function makeUser(string $roleName): User
    {
        $role = Role::where('name', $roleName)->firstOrFail();

        return User::forceCreate([
            'full_name' => ucfirst(str_replace('_', ' ', $roleName)) . ' M14',
            'role_name' => $roleName,
            'role_id' => $role->id,
            'email' => $roleName . '.m14@example.test',
            'password' => 'x',
            'status' => 'active',
            'created_at' => time(),
        ]);
    }

    /** @return array{overlay:int,version:int,item:int,assignment:?int,workflow:int} */
    private function seedLegacyRows(string $code, bool $withAssignment): array
    {
        $now = now()->toDateTimeString();

        $overlayId = DB::table('iso_overlays')->insertGetId([
            'code' => $code,
            'name' => json_encode(['en' => strtoupper($code)]),
            'description' => null,
            'flinkiso_standard_id' => null,
            'framework_label' => null,
            'current_version_id' => null,
            'is_active' => 1,
            'created_by' => $this->admin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $versionId = DB::table('iso_overlay_versions')->insertGetId([
            'overlay_id' => $overlayId,
            'version_no' => 1,
            'edition' => null,
            'meta' => null,
            'status' => 'published',
            'parent_version_id' => null,
            'content_hash' => str_repeat('a', 64),
            'hash_scheme' => null,
            'change_note' => null,
            'published_at' => $now,
            'published_by' => $this->admin->id,
            'archived_at' => null,
            'archived_by' => null,
            'created_by' => $this->admin->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('iso_overlays')->where('id', $overlayId)->update(['current_version_id' => $versionId]);

        $itemId = DB::table('iso_overlay_items')->insertGetId([
            'version_id' => $versionId,
            'type' => 'clause',
            'key' => 'clause-1',
            'parent_key' => null,
            'ref_source' => 'none',
            'ref_table' => null,
            'ref_id' => null,
            'label' => json_encode(['en' => 'Clause 1']),
            'sort_order' => 0,
            'data' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $assignmentId = null;
        if ($withAssignment) {
            $assignmentId = DB::table('iso_overlay_assignments')->insertGetId([
                'overlay_id' => $overlayId,
                'target_type' => 'department',
                'target_ref' => 'dept-test-1',
                'is_active' => 1,
                'assigned_by' => $this->admin->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $workflowId = DB::table('iso_content_workflows')->insertGetId([
            'technical_key' => 'default_workflow_' . Str::lower(Str::random(4)),
            'category' => 'document',
            'name' => json_encode(['en' => 'Workflow']),
            'description' => null,
            'states' => json_encode([['key' => 'draft', 'kind' => 'initial']]),
            'transitions' => json_encode([]),
            'roles' => null,
            'settings' => null,
            'version' => 1,
            'is_active' => 1,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        return [
            'overlay' => $overlayId,
            'version' => $versionId,
            'item' => $itemId,
            'assignment' => $assignmentId,
            'workflow' => $workflowId,
        ];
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
        $tables = (new MigrationRollback())->requiredTables();
        $sql = "-- MySQL dump 10.13\n-- Test-only deterministic dump\n";
        foreach ($tables as $table) {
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

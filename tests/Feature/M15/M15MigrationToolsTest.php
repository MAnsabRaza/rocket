<?php

namespace Tests\Feature\M15;

use App\Services\IsoCatalog\FailedRecordReport;
use App\Services\IsoCatalog\LegacyDataClassifier;
use App\Services\IsoCatalog\MigrationDryRun;
use App\Services\IsoCatalog\MigrationMappingEngine;
use App\Services\IsoCatalog\MigrationReportWriter;
use App\Services\IsoCatalog\MigrationRollback;
use App\Services\IsoCatalog\PreMigrationBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/** M15.4 Migration Tools verification (MT1-MT6). Verification only. */
class M15MigrationToolsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- MT1
    public function testMT1LegacyDataClassifier(): void
    {
        $records = [
            ['module' => 'iso_overlays', 'record_id' => 1, 'technical_key' => 'm8-staging-test', 'created_by' => 1,
                'assignments' => [['target_type' => 'department', 'target_ref' => 'd1', 'is_active' => true]], 'generic_content' => false, 'empty_draft' => false],
            ['module' => 'iso_overlays', 'record_id' => 2, 'technical_key' => 'default_iso_pack', 'created_by' => null,
                'generic_content' => true, 'empty_draft' => false],
            ['module' => 'iso_overlays', 'record_id' => 3, 'technical_key' => 'iso9001_2015_company', 'created_by' => 1,
                'generic_content' => false, 'empty_draft' => true],
            ['module' => 'iso_overlays', 'record_id' => 4, 'technical_key' => 'x-user-overlay', 'created_by' => 1,
                'generic_content' => false, 'empty_draft' => false],
            ['module' => 'iso_content_forms', 'record_id' => 5, 'technical_key' => 'training-form', 'created_by' => null,
                'generic_content' => true, 'empty_draft' => false],
            ['module' => 'iso_overlays', 'record_id' => 6, 'technical_key' => 'x-retired', 'created_by' => null,
                'generic_content' => false, 'empty_draft' => false, 'is_active' => false],
        ];

        $report = app(LegacyDataClassifier::class)->classifyRecords($records);
        $byKey = [];
        foreach ($report['records'] as $row) {
            $byKey[$row['technical_key']] = $row['category'];
        }

        foreach (['A', 'B', 'C', 'D'] as $category) {
            $this->assertContains($category, array_values($byKey));
        }
        $this->assertSame('A', $byKey['m8-staging-test']);
        $this->assertSame('D', $byKey['iso9001_2015_company']);
        $this->assertSame('C', $byKey['default_iso_pack']);
        $this->assertTrue($report['read_only']);

        // No classifier reads or writes the DB for classifyRecords().
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('iso_overlays')->count());

        // Classification report generation uses the shipped read-only exporter.
        $tmp = $this->tempDir('m15_classify');
        $classifier = new LegacyDataClassifier(null, new MigrationReportWriter($tmp));
        $path = $classifier->export('csv');
        $this->assertFileExists($path);
        $this->assertGreaterThan(0, filesize($path));
    }

    // ---------------------------------------------------------------- MT2
    public function testMT2MigrationMappingEngine(): void
    {
        $engine = new MigrationMappingEngine();
        $mappings = $engine->loadMappings();
        $this->assertCount(15, $mappings, 'Exactly 15 shipped mappings.');

        $expectedKeys = [
            'qms_doc_version', 'qms_doc_created_date', 'qms_doc_effective_date', 'qms_doc_expiry_date',
            'qms_doc_review_date', 'qms_doc_owner', 'qms_doc_status', 'qms_doc_approval_state',
            'lead_policy_approval_date', 'res_resource_owner', 'res_resource_review_date',
            'ops_process_owner', 'ca_responsible_person', 'ca_due_date', 'env_aspect_review_date',
        ];
        $this->assertSame($expectedKeys, array_keys($mappings));

        // Every mapping runs and validates on a minimal source value.
        $samples = [
            'qms_doc_version' => '1.0', 'qms_doc_created_date' => '2026-01-02',
            'qms_doc_effective_date' => '2026-01-03', 'qms_doc_expiry_date' => '2027-01-03',
            'qms_doc_review_date' => '2026-06-03', 'qms_doc_owner' => 'q@example.test',
            'qms_doc_status' => 'approved', 'qms_doc_approval_state' => 'approved',
            'lead_policy_approval_date' => '2026-02-04', 'res_resource_owner' => 'o@example.test',
            'res_resource_review_date' => '2026-07-04', 'ops_process_owner' => 'p@example.test',
            'ca_responsible_person' => 'c@example.test', 'ca_due_date' => '2026-08-05',
            'env_aspect_review_date' => '2026-09-06',
        ];
        foreach ($mappings as $source => $mapping) {
            $this->assertNotSame([], $engine->targetsFor($source));
            $value = $samples[$source] ?? '2026-01-01';
            $extra = $source === 'qms_doc_approval_state'
                ? ['qms_doc_approved_by' => 'a@example.test', 'qms_doc_approval_date' => '2026-02-05']
                : [];
            $mapped = $engine->mapRecord(array_merge([$source => $value], $extra));
            $this->assertTrue($engine->validateMapping($mapped), $source . ' must validate.');
        }

        $this->assertSame('2026-12-31', $engine->mapRecord(['qms_doc_created_date' => '31/12/2026'])['common_created_date']);
        $this->assertSame('2026-12-31', $engine->normaliseDate('31/12/2026'));
        $this->assertSame('archived', $engine->mapRecord(['qms_doc_status' => 'obsolete'])['common_status']);
        $this->assertSame('archived', $engine->mapRecord(['qms_doc_status' => 'expired'])['common_status']);
        $this->assertSame('approved', $engine->mapRecord(['qms_doc_status' => 'approved'])['common_status']);
    }

    // ---------------------------------------------------------------- MT3
    public function testMT3MigrationDryRun(): void
    {
        // Capture DB state across all tables that dry-run could plausibly touch.
        $before = [
            'iso_records' => \Illuminate\Support\Facades\DB::table('iso_records')->count(),
            'iso_overlays' => \Illuminate\Support\Facades\DB::table('iso_overlays')->count(),
            'iso_record_audit_log' => \Illuminate\Support\Facades\DB::table('iso_record_audit_log')->count(),
        ];

        $writer = new MigrationReportWriter($this->tempDir('m15_dry'));
        $dryRun = new MigrationDryRun(new MigrationMappingEngine(), new FailedRecordReport($writer), $writer);

        $records = [
            ['id' => 1, 'technical_key' => 'DOC-1', 'qms_doc_version' => '1.0', 'qms_doc_status' => 'approved', 'qms_doc_created_date' => '2026-01-01'],
            ['id' => 2, 'technical_key' => 'DOC-2', 'qms_doc_created_date' => 'not-a-date'],
            ['id' => null, 'technical_key' => null], // no key
        ];

        $result = $dryRun->run($records);

        $this->assertTrue($result['dry_run']);
        $this->assertTrue($result['read_only']);
        $this->assertSame(3, $result['total_records']);
        $this->assertSame(1, $result['would_migrate']);
        $this->assertSame(2, $result['would_fail']);
        $this->assertSame($result['would_migrate'] + $result['would_fail'], $result['total_records']);
        $this->assertGreaterThan(0, $result['estimated_seconds']);
        $this->assertArrayHasKey('qms_doc_version', $result['field_mappings']);

        $after = [
            'iso_records' => \Illuminate\Support\Facades\DB::table('iso_records')->count(),
            'iso_overlays' => \Illuminate\Support\Facades\DB::table('iso_overlays')->count(),
            'iso_record_audit_log' => \Illuminate\Support\Facades\DB::table('iso_record_audit_log')->count(),
        ];
        $this->assertSame($before, $after, 'Dry run must not write.');
    }

    // ---------------------------------------------------------------- MT4
    public function testMT4FailedRecordReport(): void
    {
        $writer = new MigrationReportWriter($this->tempDir('m15_failed'));
        $report = new FailedRecordReport($writer);

        $failed = [[
            'record_id' => 2, 'technical_key' => 'DOC-2', 'failure_code' => 'invalid_date',
            'failure_field' => 'common_created_date', 'failure_reason' => 'The field must be a valid date.',
        ]];

        $rows = $report->rows($failed);
        $this->assertSame('2', $rows[0]['record_id']);
        $this->assertSame('DOC-2', $rows[0]['technical_key']);
        $this->assertSame('invalid_date', $rows[0]['failure_code']);
        $this->assertNotSame('', $rows[0]['failure_reason']);
        $this->assertNotSame('', $rows[0]['suggested_fix']);

        $csv = $report->generate($failed);
        foreach (['record_id', 'technical_key', 'failure_reason', 'suggested_fix', 'DOC-2', 'invalid_date'] as $needle) {
            $this->assertStringContainsString($needle, $csv);
        }

        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $path = $report->export($failed, $format);
            $this->assertFileExists($path);
            $this->assertGreaterThan(0, filesize($path));
        }
    }

    // ---------------------------------------------------------------- MT5
    public function testMT5PreMigrationBackup(): void
    {
        $directory = $this->tempDir('m15_backup');
        $backup = new PreMigrationBackup(fn () => $this->backupSql(), $directory);

        $path = $backup->backup($this->testDatabaseName());
        $this->assertFileExists($path);
        $this->assertGreaterThan(0, filesize($path));
        $this->assertFileExists($path . '.sha256');
        $this->assertTrue($backup->verify($path));
        $this->assertSame(hash('sha256', (string) file_get_contents($path)), $backup->checksum($path));
        $this->assertStringContainsString('-- Dump completed', (string) file_get_contents($path));

        file_put_contents($path, "\n-- tampered", FILE_APPEND);
        $this->assertFalse($backup->verify($path), 'SHA-256 mismatch must be detected.');

        // Restore a verified backup, then prove empty backups are refused.
        $good = new PreMigrationBackup(fn () => $this->backupSql(), $directory);
        try {
            $good->backupFromSql($this->testDatabaseName(), '');
            $this->fail('Empty backup must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('empty', strtolower($e->getMessage()));
        }
    }

    // ---------------------------------------------------------------- MT6
    public function testMT6MigrationRollback(): void
    {
        $directory = $this->tempDir('m15_rollback');
        $backup = new PreMigrationBackup(fn () => $this->backupSql(), $directory);
        $path = $backup->backup($this->testDatabaseName());

        $called = null;
        $rollback = new MigrationRollback(function (string $file) use (&$called): bool {
            $called = $file;

            return true;
        }, $backup);

        // Dry run first.
        $dry = $rollback->dryRun($path);
        $this->assertTrue($dry['exists']);
        $this->assertTrue($dry['checksum_verified']);
        $this->assertGreaterThanOrEqual(count($rollback->requiredTables()), $dry['table_count']);
        $this->assertTrue($dry['would_restore']);
        $this->assertSame([], $dry['warnings']);

        // SQL script generated.
        $script = $rollback->generateScript($path);
        $this->assertFileExists($script);
        $this->assertStringContainsString('SOURCE', (string) file_get_contents($script));

        // confirm=false refused.
        try {
            $rollback->rollback($path);
            $this->fail('Rollback without confirmation must be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('confirmation', strtolower($e->getMessage()));
        }
        $this->assertNull($called);

        // confirm=true runs and verifies.
        $this->assertTrue($rollback->rollback($path, true));
        $this->assertSame(realpath($path), $called);
        $this->assertTrue($rollback->verify(), 'Rollback verification must pass on a complete dump.');
    }

    /** Resolve the isolated testing database instead of assuming a fixed name. */
    private function testDatabaseName(): string
    {
        $database = (string) config('database.connections.mysql.database');
        if ($database === '') {
            $database = (string) (getenv('DB_DATABASE') ?: 'testing');
        }

        return $database;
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

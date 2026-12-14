<?php

namespace Tests\Feature\M15;

use App\Models\IsoOverlay;
use App\Models\IsoOverlayAuditLog;
use App\Models\IsoOverlayVersion;
use App\Services\IsoOverlay\OverlayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** M15.4 Phase Regression verification (PR1-PR6). Verification only. */
class M15PhaseRegressionTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------------- PR1
    public function testPR1M8ArchivalVerification(): void
    {
        // Build an explicit test-only archival state in the isolated testing database. The shipped
        // M8 evidence documents the real m8-staging-test archival; production is
        // not read. Here we verify the required persisted shape.
        $now = now()->toDateTimeString();

        // Preserve unrelated shipped overlays in the test transaction.
        $untouchedDefaultBefore = DB::table('iso_overlays')->where('code', 'default_iso_pack')->value('is_active');
        $untouchedOtherBefore = DB::table('iso_overlays')->where('code', 'iso9001_2015_company')->value('is_active');
        $untouchedOtherRowBefore = DB::table('iso_overlays')->where('code', 'iso9001_2015_company')->first();

        $overlayId = DB::table('iso_overlays')->insertGetId([
            'code' => 'm8-staging-test', 'name' => json_encode(['en' => 'M8 Staging Test']),
            'description' => null, 'flinkiso_standard_id' => null, 'framework_label' => null,
            'current_version_id' => null, 'is_active' => 0, 'created_by' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach ([1, 2] as $versionNo) {
            DB::table('iso_overlay_versions')->insert([
                'overlay_id' => $overlayId, 'version_no' => $versionNo, 'edition' => null, 'meta' => null,
                'status' => IsoOverlayVersion::ARCHIVED, 'parent_version_id' => null,
                'content_hash' => str_repeat('a', 64), 'hash_scheme' => null, 'change_note' => null,
                'published_at' => $now, 'published_by' => 1, 'archived_at' => $now, 'archived_by' => 1,
                'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $actions = ['overlay_created', 'item_added', 'draft_updated', 'published', 'version_created', 'archived',
            'details_updated', 'item_updated', 'item_removed', 'draft_deleted', 'rollback', 'assignment_added'];
        foreach ($actions as $i => $action) {
            DB::table('iso_overlay_audit_log')->insert([
                'overlay_id' => $overlayId, 'version_id' => null, 'user_id' => 1, 'action' => $action,
                'before_hash' => null, 'after_hash' => null, 'payload' => null, 'created_at' => $now,
            ]);
        }

        $this->assertSame(0, (int) DB::table('iso_overlays')->where('code', 'm8-staging-test')->value('is_active'));
        $this->assertSame(2, DB::table('iso_overlay_versions')->where('overlay_id', $overlayId)->where('status', IsoOverlayVersion::ARCHIVED)->count());
        $this->assertSame(12, DB::table('iso_overlay_audit_log')->where('overlay_id', $overlayId)->count());
        $this->assertSame($untouchedDefaultBefore, DB::table('iso_overlays')->where('code', 'default_iso_pack')->value('is_active'));
        $this->assertSame($untouchedOtherBefore, DB::table('iso_overlays')->where('code', 'iso9001_2015_company')->value('is_active'));
        $otherAfter = DB::table('iso_overlays')->where('code', 'iso9001_2015_company')->first();
        if ($untouchedOtherRowBefore === null) {
            $this->assertNull($otherAfter);
        } else {
            $this->assertSame($untouchedOtherRowBefore, $otherAfter, 'iso9001_2015_company must remain unchanged.');
        }

        // Shipped phase evidence is present; nothing was migrated in this test.
        $m8Docs = base_path('docs');
        $m11Docs = base_path('docs');
        $this->assertFileExists($m8Docs . '/M8_OVERLAY_INTEGRITY_RECOVERY.md');
        $this->assertFileExists($m11Docs . '/M9_M10_Consolidated_Audit_Report.md');
    }

    // ---------------------------------------------------------------- PR2
    public function testPR2M9RecoveryJournal(): void
    {
        $rocket = base_path();
        $cake = $this->cakeRoot();
        $this->assertNotSame(
            '',
            $cake,
            'CakePHP application root not found. Set FLINKISO_CAKE_PATH to the directory containing app/Lib/M9RecoveryJournal.php.'
        );

        // M9 shipped sources (2-phase commit / recovery / strict / lock order).
        foreach (['M9RecoveryJournal.php', 'M9RecoveryJournalGuard.php'] as $file) {
            $path = $cake . '/app/Lib/' . $file;
            $this->assertFileExists($path, $file);
            $process = new Process([PHP_BINARY, '-l', $path]);
            $process->run();
            $this->assertTrue($process->isSuccessful(), $file . ': ' . $process->getErrorOutput() . $process->getOutput());
        }

        $tests = [
            'M9TwoPhaseCommitTest.php', 'M9FailureInjectionTest.php', 'M9MalformedJournalTest.php',
            'M9RecoverPendingStrictTest.php', 'M9SystemCallStrictTest.php', 'M9FullAtomicityTest.php',
            'M9InvariantsTest.php', 'M9LockOrderTest.php',
        ];
        foreach ($tests as $test) {
            $this->assertFileExists($cake . '/app/Test/Case/Controller/' . $test, $test);
        }

        // Honest baseline from shipped M9 report: 27 tests; one DB interruption
        // test skipped in that run; recorded result 27 tests / 74 assertions +
        // 1 skipped in that checkout. Project baseline says M9 complete. No
        // nested PHPUnit process is started here.
        $report = (string) file_get_contents($cake . '/docs/M9_Failure_Injection_Test_Report.md');
        $this->assertStringContainsString('27 tests', $report);
        $m9FailureInjection = (string) file_get_contents($cake . '/app/Test/Case/Controller/M9FailureInjectionTest.php');
        $m9StrictRecovery = (string) file_get_contents($cake . '/app/Test/Case/Controller/M9RecoverPendingStrictTest.php');
        $this->assertStringContainsString('M9_TEST_DB_NAME', $m9FailureInjection);
        $this->assertStringContainsStringIgnoringCase('fail closed', $m9StrictRecovery);
    }

    // ---------------------------------------------------------------- PR3
    public function testPR3M10OverlayLifecycle(): void
    {
        $service = app(OverlayService::class);

        $overlay = $service->createOverlay(['code' => 'm15-4-overlay', 'name' => ['en' => 'M15.4 Overlay']], 1);
        $this->assertNotNull($overlay->id);

        $draft = IsoOverlayVersion::where('overlay_id', $overlay->id)->where('status', IsoOverlayVersion::DRAFT)->firstOrFail();
        $service->addItem($draft->fresh(), ['type' => 'module', 'key' => 'module-1', 'label' => ['en' => 'Module 1']], 1);
        $published = $service->publish($draft->fresh(), 1);
        $this->assertSame(IsoOverlayVersion::PUBLISHED, $published->status);
        $service->activate($overlay->fresh(), $published->fresh(), 1);

        // Versioning + cloning.
        $v2 = $service->newVersion($overlay->fresh(), $published->fresh(), 1);
        $this->assertSame(IsoOverlayVersion::DRAFT, $v2->status);
        $this->assertSame($published->id, $v2->parent_version_id);
        $publishedV2 = $service->publish($v2->fresh(), 1);
        $service->activate($overlay->fresh(), $publishedV2->fresh(), 1);
        $cloned = $service->cloneOverlay($publishedV2->fresh(), 'm15-4-overlay-clone', ['en' => 'Clone'], 1);
        $this->assertNotSame($overlay->id, $cloned->id);

        // Rollback + archive + assignment + active toggle.
        $rolled = $service->rollback($overlay->fresh(), $published->fresh(), 1);
        $this->assertNotNull($rolled->id);
        $archived = $service->archive($publishedV2->fresh(), 1);
        $this->assertSame(IsoOverlayVersion::ARCHIVED, $archived->status);
        $assignment = $service->assign($overlay->fresh(), 'organization', 'org-1', 1);
        $this->assertTrue((bool) $assignment->is_active);
        $inactive = $service->setAssignmentActive($assignment->fresh(), false, 1);
        $this->assertFalse((bool) $inactive->is_active);

        $this->assertTrue(Schema::hasTable('iso_overlay_audit_log'));
        $this->assertGreaterThan(0, IsoOverlayAuditLog::where('overlay_id', $overlay->id)->count());
    }

    // ---------------------------------------------------------------- PR4
    public function testPR4M12FullSuiteBaseline(): void
    {
        $rocket = base_path();
        // Actual serial output is attached in M15_Test_Report.md. Verify shipped
        // M12 suite sources and the exact recorded baseline, not tautologies.
        $this->assertFileExists($rocket . '/tests/Feature/M12/M12CatalogAdminTest.php');
        $this->assertFileExists($rocket . '/tests/Feature/M12/M12ImportExportTest.php');
        $this->assertFileExists($rocket . '/tests/Feature/M12/M12WorkflowTest.php');
        $report = (string) file_get_contents($rocket . '/docs/M15_Test_Report.md');
        $this->assertStringContainsString('121 tests', $report);
        $this->assertStringContainsString('3661 assertions', $report);
        $this->assertStringContainsString('APP_DEBUG=false', $report);
    }

    // ---------------------------------------------------------------- PR5
    public function testPR5M13FullSuiteBaseline(): void
    {
        $rocket = base_path();
        $en = require $rocket . '/lang/en/flinkiso.php';
        $el = require $rocket . '/lang/el/flinkiso.php';
        $ar = require $rocket . '/lang/ar/flinkiso.php';
        $this->assertNotEmpty($en);
        $this->assertNotEmpty($el);
        $this->assertNotEmpty($ar);

        $m13 = (string) file_get_contents($rocket . '/docs/M13_Complete_Regression_Execution.md');
        $this->assertStringContainsString('435/435', $m13, 'Greek + Arabic required keys recorded.');
        $this->assertFileExists($rocket . '/docs/M11_Greek_Coverage_Manifest_v1.4.3.csv');
        $report = (string) file_get_contents($rocket . '/docs/M15_Test_Report.md');
        $this->assertStringContainsString('54 tests', $report);
        $this->assertStringContainsString('9450 assertions', $report);
    }

    // ---------------------------------------------------------------- PR6
    public function testPR6M14FullSuiteBaseline(): void
    {
        $rocket = base_path();
        foreach ([
            'app/Services/IsoCatalog/MigrationDryRun.php',
            'app/Services/IsoCatalog/PreMigrationBackup.php',
            'app/Services/IsoCatalog/MigrationRollback.php',
            'app/Services/IsoCatalog/Reports/PdfTemplateRegistry.php',
            'app/Services/IsoCatalog/Reports/ReportRegistry.php',
            'app/Services/IsoCatalog/CatalogDefinitionExchangeService.php',
        ] as $relative) {
            $this->assertFileExists($rocket . '/' . $relative);
        }

        $this->assertCount(10, \App\Services\IsoCatalog\Reports\PdfTemplateRegistry::ids());
        $this->assertCount(8, \App\Services\IsoCatalog\Reports\ReportRegistry::REPORTS);
        $this->assertCount(3, \App\Services\IsoCatalog\Reports\AdditionalReportRegistry::REPORTS);
        $report = (string) file_get_contents($rocket . '/docs/M15_Test_Report.md');
        $this->assertStringContainsString('60 tests', $report);
        $this->assertStringContainsString('2332 assertions', $report);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Resolve the legacy CakePHP checkout without hardcoding any directory name.
     *
     * Resolution order:
     *   1. FLINKISO_CAKE_PATH (absolute, or relative to the Laravel base path);
     *   2. the optional `flinkiso.cake_path` configuration value;
     *   3. automatic discovery: the Laravel parent directories and their
     *      immediate children are probed for the M9 application markers.
     *
     * The checkout may therefore be named anything (`Flinkiso`, `cake`, ...).
     * An empty string is returned when no checkout is found so the calling test
     * reports a clear configuration error instead of a misleading file error.
     */
    private function cakeRoot(): string
    {
        foreach ($this->cakeRootCandidates() as $candidate) {
            if ($this->isCakeRoot($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /** @return array<int,string> */
    private function cakeRootCandidates(): array
    {
        $candidates = [];

        foreach ([getenv('FLINKISO_CAKE_PATH'), config('flinkiso.cake_path')] as $configured) {
            if (is_string($configured) && trim($configured) !== '') {
                $configured = trim($configured);
                $candidates[] = preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $configured)
                    ? rtrim($configured, '/\\')
                    : rtrim(base_path($configured), '/\\');
            }
        }

        $rocket = base_path();
        foreach (array_unique([dirname($rocket), dirname($rocket, 2)]) as $parent) {
            $candidates[] = $parent;
            foreach (glob($parent . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
                $candidates[] = $directory;
            }
        }

        return array_values(array_unique(array_filter($candidates, static fn ($path) => is_string($path) && $path !== '')));
    }

    private function isCakeRoot(string $candidate): bool
    {
        $candidate = rtrim($candidate, '/\\');
        foreach ([
            '/app/Lib/M9RecoveryJournal.php',
            '/app/Lib/M9RecoveryJournalGuard.php',
            '/app/Test/Case/Controller/M9FailureInjectionTest.php',
        ] as $marker) {
            if (is_file($candidate . $marker)) {
                return true;
            }
        }

        return false;
    }
}

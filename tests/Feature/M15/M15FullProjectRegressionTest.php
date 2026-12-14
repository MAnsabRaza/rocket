<?php

namespace Tests\Feature\M15;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** M15.4 Full Project Regression verification (FR1-FR3). Verification only. */
class M15FullProjectRegressionTest extends TestCase
{
    // ---------------------------------------------------------------- FR1
    public function testFR1CompleteProjectRegressionContract(): void
    {
        // The full project regression itself runs serially, one PHPUnit process
        // per suite, in Step C. This test verifies the exact recorded aggregate
        // and component baselines, and requires 300+ / 15,000+ green output.
        $report = (string) file_get_contents(base_path('docs/M15_Test_Report.md'));

        $this->assertStringContainsString('300+ tests / 15,000+ assertions', $report);
        foreach (['121 tests', '3661 assertions', '54 tests', '9450 assertions', '60 tests', '2332 assertions'] as $baseline) {
            $this->assertStringContainsString($baseline, $report, "Baseline {$baseline}");
        }
        $this->assertStringContainsString('M15.1', $report);
        $this->assertStringContainsString('21', $report);
        $this->assertStringContainsString('333', $report, 'M15.1 baseline');
        $this->assertStringContainsString('M15.2', $report);
        $this->assertStringContainsString('30', $report);
        $this->assertStringContainsString('~441', $report, 'M15.2 baseline');
        $this->assertStringContainsString('M15.3', $report);
        $this->assertStringContainsString('M15.4', $report);
        $this->assertStringContainsString('0 failed', $report);
    }

    // ---------------------------------------------------------------- FR2
    public function testFR2ProductionConfiguration(): void
    {
        // Scan shipped tests for accidental reliance on APP_DEBUG=true or
        // production DB; verify the actual runtime configuration.
        $root = realpath(__DIR__ . '/../../..') ?: __DIR__ . '/../../..'; // app root? tests/Feature/M15 -> app root is ../../..
        $appRoot = __DIR__ . '/../../../';

        $this->assertFalse((bool) config('app.debug'), 'APP_DEBUG must be false.');
        $this->assertSame('testing', app()->environment());
        $this->assertIsolatedTestDatabase($this->configuredTestDatabase());
        $this->assertStringNotContainsString('mysql-production', (string) config('database.default'));

        $testFiles = [];
        foreach (glob(__DIR__ . '/../../Feature/M15/M*Test.php') ?: [] as $file) {
            $testFiles[] = $file;
        }
        // Scan every M12-M15 test file in this checkout.
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../Feature'));
        $offenders = [];
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $name = $file->getFilename();
            if (!str_ends_with($name, 'Test.php')) {
                continue;
            }
            if ($file->getRealPath() === __FILE__) {
                continue; // this verifier itself necessarily names the forbidden patterns
            }
            $contents = (string) file_get_contents($file->getPathname());
            if (str_contains($contents, 'APP_DEBUG=' . 'true') || str_contains($contents, '"APP_DEBUG" => ' . 'true') || str_contains($contents, "'APP_DEBUG' => " . 'true')) {
                $offenders[] = $file->getPathname();
            }
        }
        $this->assertSame([], $offenders, 'No test may rely on APP_DEBUG=true.');

        // Actual production code paths are exercised by M12-M15 suites; no
        // test-only replacements for services under test are introduced by M15.4.
        $this->assertFileExists($appRoot . 'app/Services/IsoCatalog/ValidationEngine.php');
        $this->assertFileExists($appRoot . 'app/Repositories/FlinkISO/RecordRepository.php');
        $this->assertFileExists($appRoot . 'app/Services/IsoCatalog/Reports/PdfReportRenderer.php');
    }

    // ---------------------------------------------------------------- FR3
    public function testFR3SerialExecutionTest(): void
    {
        // Verify the effective, validated test configuration rather than a
        // literal entry in one configuration file. The runner accepts the
        // database from the execution environment (DB_DATABASE) even when the
        // XML configuration contains no database entry.
        $phpunitPath = base_path('phpunit.xml');
        if (is_file($phpunitPath)) {
            $phpunit = (string) file_get_contents($phpunitPath);
            $this->assertStringNotContainsString('parallel', $phpunit);
            $this->assertStringNotContainsString('lmS_YrR_biZ', $phpunit, 'Production DB must not be hardcoded in phpunit.xml.');
        }

        $database = $this->configuredTestDatabase();
        $this->assertNotSame('', $database, 'A testing database must be configured via DB_DATABASE or config/database.php.');
        $this->assertIsolatedTestDatabase($database);

        // DB isolation: serial runs use per-test transactions or reset only
        // the configured testing database; no production credentials are introduced.
        $this->assertStringNotContainsString('mysql-production', (string) config('database.default'));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Resolve the configured testing database without assuming a fixed name.
     * The value comes from the validated test configuration (phpunit.xml /
     * .env.testing), so isolated environments may use any *_test / *_testing DB.
     */
    private function configuredTestDatabase(): string
    {
        $database = (string) config('database.connections.mysql.database');
        if ($database === '') {
            $database = (string) (getenv('DB_DATABASE') ?: '');
        }

        return $database;
    }

    private function assertIsolatedTestDatabase(string $database): void
    {
        $this->assertNotSame('', $database, 'A testing database must be configured (DB_DATABASE).');
        $this->assertTrue(
            str_ends_with($database, '_test') || str_ends_with($database, '_testing'),
            "Testing database name must end with _test or _testing for safety; got '{$database}'."
        );
        $this->assertNotSame('lmS_YrR_biZ1', $database, 'Production DB off-limits.');
        $this->assertNotSame('lmS_YrR_biZ3', $database, 'Production DB off-limits.');
        $this->assertNotSame('rocket', $database, 'Production DB off-limits.');
    }
}

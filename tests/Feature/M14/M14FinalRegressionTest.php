<?php

namespace Tests\Feature\M14;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * M14.5 — whole-project regression (R1–R7).
 *
 * Each suite is executed in its own PHPUnit subprocess so a regression in one
 * area cannot be masked by in-process state, and so this test proves the exact
 * command a release engineer would run. Results are cached per suite inside
 * this process, so R7's aggregate “full suite” assertion reuses the runs from
 * R1–R6 instead of executing them twice.
 *
 * @group final-regression
 */
class M14FinalRegressionTest extends TestCase
{
    /** @var array<string, array{exit:int, output:string, tests:int, assertions:int}> */
    private static array $results = [];

    protected function tearDown(): void
    {
        // Child suites migrate:fresh. Force the next in-process test class to
        // rebuild the schema instead of trusting a stale RefreshDatabase flag.
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    /** R1 — the frozen M12.1–M12.8 suite is still green. */
    public function testR1M12TestsStillGreen(): void
    {
        $this->assertGreen($this->runSuite('m12', 'tests/Feature/M12', 121), 'M12');
    }

    /** R2 — the frozen M13.1–M13.5 suite is still green. */
    public function testR2M13TestsStillGreen(): void
    {
        $this->assertGreen($this->runSuite('m13', 'tests/Feature/M13', 54), 'M13');
    }

    /** R3 — M14.1 legacy migration utilities. */
    public function testR3M14_1TestsStillGreen(): void
    {
        $this->assertGreen($this->runSuite('m14_1', 'tests/Feature/M14/M14MigrationTest.php', 8), 'M14.1');
    }

    /** R4 — M14.2 additional reports. */
    public function testR4M14_2TestsStillGreen(): void
    {
        $this->assertGreen($this->runSuite('m14_2', 'tests/Feature/M14/M14AdditionalReportsTest.php', 8), 'M14.2');
    }

    /** R5 — M14.3 PDF branding. */
    public function testR5M14_3TestsStillGreen(): void
    {
        $this->assertGreen($this->runSuite('m14_3', 'tests/Feature/M14/M14PdfBrandingTest.php', 6), 'M14.3');
    }

    /** R6 — M14.4 round-trip, edge cases and performance. */
    public function testR6M14_4TestsStillGreen(): void
    {
        $this->assertGreen($this->runSuite('m14_4_round_trip', 'tests/Feature/M14/M14CatalogRoundTripTest.php', 10), 'M14.4 round-trip');
        $this->assertGreen($this->runSuite('m14_4_edge_cases', 'tests/Feature/M14/M14CatalogEdgeCaseTest.php', 8), 'M14.4 edge cases');
        $this->assertGreen($this->runSuite('m14_4_performance', 'tests/Feature/M14/M14CatalogPerformanceTest.php', 5), 'M14.4 performance');
    }

    /** R7 — full M12 + M13 + M14 aggregate, all green. */
    public function testR7NoRegressionIntroduced(): void
    {
        $suites = [
            'M12' => [$this->runSuite('m12', 'tests/Feature/M12', 121), 121],
            'M13' => [$this->runSuite('m13', 'tests/Feature/M13', 54), 54],
            'M14.1' => [$this->runSuite('m14_1', 'tests/Feature/M14/M14MigrationTest.php', 8), 8],
            'M14.2' => [$this->runSuite('m14_2', 'tests/Feature/M14/M14AdditionalReportsTest.php', 8), 8],
            'M14.3' => [$this->runSuite('m14_3', 'tests/Feature/M14/M14PdfBrandingTest.php', 6), 6],
            'M14.4 round-trip' => [$this->runSuite('m14_4_round_trip', 'tests/Feature/M14/M14CatalogRoundTripTest.php', 10), 10],
            'M14.4 edge cases' => [$this->runSuite('m14_4_edge_cases', 'tests/Feature/M14/M14CatalogEdgeCaseTest.php', 8), 8],
            'M14.4 performance' => [$this->runSuite('m14_4_performance', 'tests/Feature/M14/M14CatalogPerformanceTest.php', 5), 5],
            'M14.5 integration' => [$this->runSuite('m14_5_integration', 'tests/Feature/M14/M14IntegrationTest.php', 8), 8],
        ];

        $totalTests = 0;
        $totalAssertions = 0;
        foreach ($suites as $label => [$result, $minimum]) {
            $this->assertGreen($result, $label, $minimum);
            $totalTests += $result['tests'];
            $totalAssertions += $result['assertions'];
        }

        $this->assertGreaterThanOrEqual(228, $totalTests, 'Full M12+M13+M14 aggregate must contain at least 228 tests.');
        $this->assertGreaterThanOrEqual(13000, $totalAssertions, 'Full aggregate must contain at least 13,000 assertions.');
        $this->assertSame(0, $this->countFailures(), 'No subprocess may report failures.');
        $this->assertSame(0, $this->countErrors(), 'No subprocess may report errors.');

        fwrite(STDERR, sprintf(
            "\nM14.5 aggregate: %d tests, %d assertions across 9 suites (all green).\n",
            $totalTests,
            $totalAssertions
        ));
    }

    // ------------------------------------------------------------------ runner

    /**
     * Run (or reuse) a PHPUnit suite in an isolated subprocess.
     *
     * @return array{exit:int, output:string, tests:int, assertions:int}
     */
    private function runSuite(string $key, string $target, int $minimumTests): array
    {
        if (isset(self::$results[$key])) {
            return self::$results[$key];
        }

        $phpunit = base_path('vendor/bin/phpunit');
        $this->assertFileExists($phpunit, 'PHPUnit binary must exist.');

        // Release this process's DB connection so the child's migrate:fresh is not
        // blocked by a lingering handle. The child inherits APP_ENV=testing.
        DB::disconnect();

        $process = new Process(
            [PHP_BINARY, $phpunit, $target, '--no-coverage', '--colors=never'],
            base_path(),
            // Nested children never collect coverage. Turning Xdebug off removes
            // its execution hooks, which is the main avoidable timeout cost on
            // client harnesses that load Xdebug globally. Test logic is unchanged.
            ['XDEBUG_MODE' => 'off'],
            null,
            3600.0
        );
        $startedAt = microtime(true);
        $process->run();
        $seconds = round(microtime(true) - $startedAt, 3);
        $output = $process->getOutput() . $process->getErrorOutput();
        $exit = $process->getExitCode() ?? 1;

        [$tests, $assertions] = $this->parseCounts($output);

        // Persist the raw child output so the evidence pack can quote it verbatim.
        $directory = storage_path('app/m14_5_evidence');
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $command = 'vendor/bin/phpunit ' . $target . ' --no-coverage --colors=never';
        file_put_contents($directory . '/' . $key . '.txt', $output);
        file_put_contents(
            $directory . '/suites.jsonl',
            json_encode([
                'key' => $key,
                'command' => $command,
                'exit' => $exit,
                'tests' => $tests,
                'assertions' => $assertions,
                'seconds' => $seconds,
                'php_version' => PHP_VERSION,
                'finished_at' => now()->toIso8601String(),
            ]) . "\n",
            FILE_APPEND
        );

        $result = compact('exit', 'output', 'tests', 'assertions');
        self::$results[$key] = $result;

        $this->assertGreaterThanOrEqual(
            $minimumTests,
            $tests,
            "{$key} reported {$tests} tests, expected at least {$minimumTests}."
        );

        return $result;
    }

    /** @param array{exit:int, output:string, tests:int, assertions:int} $result */
    private function assertGreen(array $result, string $label, ?int $minimumTests = null): void
    {
        $tail = $this->tail($result['output']);

        $this->assertSame(0, $result['exit'], "{$label} subprocess exited non-zero.\n{$tail}");
        $this->assertStringNotContainsString('FAILURES!', $result['output'], "{$label} reported failures.\n{$tail}");
        $this->assertStringNotContainsString('ERRORS!', $result['output'], "{$label} reported errors.\n{$tail}");
        $this->assertMatchesRegularExpression('/OK \(\d+ tests?, [\d,]+ assertions?\)/', $result['output'], "{$label} did not print a green summary.\n{$tail}");
        $this->assertGreaterThan(0, $result['tests'], "{$label} reported zero tests.\n{$tail}");
        $this->assertGreaterThan(0, $result['assertions'], "{$label} reported zero assertions.\n{$tail}");
        if ($minimumTests !== null) {
            $this->assertGreaterThanOrEqual($minimumTests, $result['tests'], "{$label} test count regressed.\n{$tail}");
        }
    }

    /** @return array{0:int, 1:int} */
    private function parseCounts(string $output): array
    {
        if (preg_match('/OK \((\d+) tests?, ([\d,]+) assertions?\)/', $output, $m)) {
            return [(int) $m[1], (int) str_replace(',', '', $m[2])];
        }
        if (preg_match('/Tests: (\d+), Assertions: ([\d,]+)/', $output, $m)) {
            return [(int) $m[1], (int) str_replace(',', '', $m[2])];
        }

        return [0, 0];
    }

    private function countFailures(): int
    {
        $count = 0;
        foreach (self::$results as $result) {
            $count += substr_count($result['output'], 'FAILURES!');
        }
        return $count;
    }

    private function countErrors(): int
    {
        $count = 0;
        foreach (self::$results as $result) {
            $count += substr_count($result['output'], 'ERRORS!');
        }
        return $count;
    }

    private function tail(string $output, int $lines = 40): string
    {
        $all = preg_split('/\r?\n/', trim($output)) ?: [];
        return implode("\n", array_slice($all, -$lines));
    }
}

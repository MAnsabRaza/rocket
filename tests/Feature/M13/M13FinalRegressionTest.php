<?php

namespace Tests\Feature\M13;

use Tests\TestCase;

/** M13.5 final regression R1-R6. Additive only; invokes existing suites, no app changes. */
class M13FinalRegressionTest extends TestCase
{
    /**
     * Per-path results for this process.
     *
     * R6 aggregates the same suites R1-R5 already executed. Reusing those
     * results removes duplicate child bootstraps and migrate:fresh runs while
     * keeping every assertion identical (the same pattern M14.5 uses for R7).
     *
     * @var array<string, array{exit:int, output:string}>
     */
    private static array $results = [];

    /** R1 M12.1-M12.8 still green. */
    public function testR1M12TestsStillGreen(): void
    {
        $this->assertPhpunitPasses('tests/Feature/M12', 'M12 regression');
    }

    /** R2 M13.1 still green. */
    public function testR2M13_1TestsStillGreen(): void
    {
        $this->assertPhpunitPasses('tests/Feature/M13/M13HelpTextTest.php', 'M13.1 M13HelpTextTest');
    }

    /** R3 M13.2 still green. */
    public function testR3M13_2TestsStillGreen(): void
    {
        $this->assertPhpunitPasses('tests/Feature/M13/M13ValidationMessageTest.php', 'M13.2 M13ValidationMessageTest');
    }

    /** R4 M13.3 still green. */
    public function testR4M13_3TestsStillGreen(): void
    {
        $this->assertPhpunitPasses('tests/Feature/M13/M13CrossFieldValidationTest.php', 'M13.3 M13CrossFieldValidationTest');
    }

    /** R5 M13.4 still green. */
    public function testR5M13_4TestsStillGreen(): void
    {
        $this->assertPhpunitPasses('tests/Feature/M13/M13TranslationTest.php', 'M13.4 M13TranslationTest');
    }

    /** R6 no regression: M12 + full pre-existing M13 + M13.5 integration remain green; this test does not recurse into itself. */
    public function testR6NoRegressionIntroduced(): void
    {
        $this->assertPhpunitPasses('tests/Feature/M12', 'M12 no regression');
        $this->assertPhpunitPasses('tests/Feature/M13/M13HelpTextTest.php', 'M13.1 no regression');
        $this->assertPhpunitPasses('tests/Feature/M13/M13ValidationMessageTest.php', 'M13.2 no regression');
        $this->assertPhpunitPasses('tests/Feature/M13/M13CrossFieldValidationTest.php', 'M13.3 no regression');
        $this->assertPhpunitPasses('tests/Feature/M13/M13TranslationTest.php', 'M13.4 no regression');
        $this->assertPhpunitPasses('tests/Feature/M13/M13IntegrationTest.php', 'M13.5 integration no regression');
    }

    private function assertPhpunitPasses(string $path, string $label): void
    {
        if (!isset(self::$results[$path])) {
            $phpunit = base_path('vendor/bin/phpunit');
            // Xdebug hooks cost time and this suite never requests coverage.
            $command = 'XDEBUG_MODE=off '
                . escapeshellarg(PHP_BINARY) . ' '
                . escapeshellarg($phpunit) . ' '
                . escapeshellarg($path) . ' --no-coverage --colors=never 2>&1';

            $output = [];
            exec($command, $output, $exitCode);

            self::$results[$path] = [
                'exit' => (int) $exitCode,
                'output' => implode("\n", $output),
            ];
        }

        $exitCode = self::$results[$path]['exit'];
        $rendered = self::$results[$path]['output'];

        $this->assertSame(0, $exitCode, $label . "\n" . $rendered);
        $this->assertStringNotContainsString('FAILURES!', $rendered, $label);
        $this->assertStringNotContainsString('ERRORS!', $rendered, $label);
    }
}

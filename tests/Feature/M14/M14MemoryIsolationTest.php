<?php

namespace Tests\Feature\M14;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * M14.5 — PHP 8.1 memory measurement isolation.
 *
 * PHP 8.1 has no memory_reset_peak_usage() (introduced in PHP 8.2), so an
 * in-process peak reading includes every test that ran earlier in the same
 * PHPUnit process. This wrapper moves the authoritative <= 256 MiB assertion
 * into a freshly spawned PHP process running `m14:memory-probe`, where the
 * peak starts at zero. The threshold stays absolute: 268,435,456 bytes.
 *
 * The probe itself seeds the frozen catalog inside one database transaction,
 * performs five complete catalog exports, records the process peak and then
 * rolls the transaction back. It reports both the measurement and the
 * before/after row counts, so transaction isolation is evidence, not a claim.
 *
 * @group m14-memory
 */
class M14MemoryIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const MEMORY_LIMIT_BYTES = 268435456; // 256 MiB, absolute.
    private const EXPORTS = 5;
    private const PROCESS_TIMEOUT_SECONDS = 300.0;

    public function testI4MemoryIsMeasuredInFreshPhpProcess(): void
    {
        $process = $this->spawnProbe();
        $raw = $process->getOutput() . $process->getErrorOutput();

        $this->assertSame(
            0,
            $process->getExitCode(),
            "Isolated memory probe exited non-zero.\n" . $this->tail($raw)
        );

        $payload = $this->decodePayload($raw);
        $this->assertNotNull($payload, "Isolated memory probe did not emit M14_MEMORY_PROBE_JSON.\n" . $this->tail($raw));

        // The reading must come from a different OS process than PHPUnit.
        $this->assertNotSame(getmypid(), (int) ($payload['pid'] ?? 0), 'Probe must run in its own OS process.');
        $this->assertSame(PHP_VERSION, (string) ($payload['php_version'] ?? ''), 'Probe must run the same PHP binary.');
        $this->assertSame('cli', (string) ($payload['php_sapi'] ?? ''));
        $this->assertSame(self::MEMORY_LIMIT_BYTES, (int) ($payload['threshold_bytes'] ?? 0));
        $this->assertSame(0, strcasecmp('256M', (string) ($payload['memory_limit'] ?? '')), 'The probe must execute under a 256M PHP memory limit.');

        // Strict acceptance: the absolute 256 MiB budget, measured from zero.
        $peak = (int) ($payload['peak_memory_bytes'] ?? PHP_INT_MAX);
        $this->assertGreaterThan(0, $peak, 'Peak memory must be a positive byte count.');
        $this->assertLessThanOrEqual(
            self::MEMORY_LIMIT_BYTES,
            $peak,
            'Isolated peak memory must stay at or below 256 MiB (268,435,456 bytes).'
        );
        $this->assertTrue((bool) ($payload['within_threshold'] ?? false), 'Probe must confirm the 256 MiB budget.');

        // The measurement must describe the complete frozen catalog.
        $this->assertSame(self::EXPORTS, (int) ($payload['exports'] ?? 0));
        $this->assertSame(141, (int) ($payload['section_counts']['fields'] ?? 0), 'Probe must export all 141 fields.');
        $this->assertSame(4, (int) ($payload['section_counts']['standards'] ?? 0));
        $this->assertSame(28, (int) ($payload['section_counts']['validation_rules'] ?? 0));

        // Transaction isolation must be proven, not assumed.
        $isolation = (array) ($payload['transaction_isolation'] ?? []);
        $this->assertTrue((bool) ($isolation['maintained'] ?? false), 'Probe transaction must roll back to the exact pre-probe state.');
        $this->assertSame(0, (int) ($isolation['transaction_level_after_rollback'] ?? -1), 'No transaction may remain open.');
        $this->assertSame('mysql', (string) ($isolation['driver'] ?? ''), 'Isolation is asserted on the production driver.');
        $this->assertSame(
            (array) ($isolation['counts_before'] ?? []),
            (array) ($isolation['counts_after_rollback'] ?? []),
            'Every seeded row must be removed by the rollback.'
        );

        $this->writeEvidence($payload, $raw);

        fwrite(STDERR, sprintf(
            "\nM14 isolated memory probe: %s bytes (%.2f MiB), PHP %s (pid %d), tx isolated=%s, limit=%s.\n",
            number_format($peak),
            $peak / 1048576,
            (string) ($payload['php_version'] ?? '?'),
            (int) ($payload['pid'] ?? 0),
            !empty($isolation['maintained']) ? 'yes' : 'no',
            (string) ($payload['memory_limit'] ?? '?')
        ));
    }

    private function spawnProbe(): Process
    {
        $mysql = (array) config('database.connections.mysql');

        $environment = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key', ''),
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) ($mysql['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string) ($mysql['port'] ?? 3306),
            'DB_DATABASE' => (string) ($mysql['database'] ?? 'rocket_test'),
            'DB_USERNAME' => (string) ($mysql['username'] ?? 'root'),
            'DB_PASSWORD' => (string) ($mysql['password'] ?? ''),
            'DB_SOCKET' => (string) ($mysql['unix_socket'] ?? ''),
            'CACHE_DRIVER' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
        ];

        $process = new Process(
            [
                PHP_BINARY,
                '-d', 'memory_limit=256M',
                base_path('artisan'),
                'm14:memory-probe',
                '--exports=' . self::EXPORTS,
                '--label=phpunit-isolated-wrapper',
                '--json',
            ],
            base_path(),
            $environment,
            null,
            self::PROCESS_TIMEOUT_SECONDS
        );

        $process->run();

        return $process;
    }

    /** @return array<string, mixed>|null */
    private function decodePayload(string $output): ?array
    {
        if (!preg_match('/^M14_MEMORY_PROBE_JSON=(\{.*\})$/m', $output, $matches)) {
            return null;
        }

        $decoded = json_decode($matches[1], true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $payload */
    private function writeEvidence(array $payload, string $rawOutput): void
    {
        $directory = storage_path('app/m14_5_evidence');
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        $evidence = [
            'probe' => $payload,
            'phpunit_pid' => getmypid(),
            'phpunit_php_version' => PHP_VERSION,
            'captured_at' => now()->toIso8601String(),
            'raw_output' => $rawOutput,
        ];

        file_put_contents(
            $directory . '/memory_probe.json',
            json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }

    private function tail(string $output, int $lines = 40): string
    {
        $all = preg_split('/\r?\n/', trim($output)) ?: [];

        return implode("\n", array_slice($all, -$lines));
    }
}

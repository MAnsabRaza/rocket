<?php

namespace App\Console\Commands;

use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * M14.5 isolated memory probe.
 *
 * Runs in its own PHP process so PHP 8.1 (which has no
 * memory_reset_peak_usage()) never inherits the peak memory of earlier
 * PHPUnit tests. The probe seeds the catalog inside a real database
 * transaction, performs the requested exports, records the process peak and
 * rolls the transaction back before exiting.
 *
 * This command deliberately refuses to run outside APP_ENV=testing. It is a
 * verification tool, not a production data operation.
 */
class M14MemoryProbe extends Command
{
    private const MEMORY_LIMIT_BYTES = 268435456; // 256 MiB, absolute.

    protected $signature = 'm14:memory-probe
        {--exports=5 : Number of complete catalog exports to execute}
        {--label= : Optional label copied into the JSON payload}
        {--json : Emit a single machine-readable JSON line}';

    protected $description = 'Measure M14 catalog export peak memory in a fresh isolated PHP process (PHP 8.1 safe).';

    public function handle(): int
    {
        if (!app()->environment('testing')) {
            $this->emit([
                'ok' => false,
                'error' => 'm14:memory-probe refuses to run outside APP_ENV=testing.',
                'app_env' => app()->environment(),
            ]);

            return 2;
        }

        $exports = max(1, (int) $this->option('exports'));
        $payload = [
            'ok' => false,
            'probe' => 'm14-memory-probe',
            'label' => (string) ($this->option('label') ?? ''),
            'pid' => getmypid(),
            'php_version' => PHP_VERSION,
            'php_sapi' => PHP_SAPI,
            'memory_limit' => (string) ini_get('memory_limit'),
            'exports' => $exports,
            'threshold_bytes' => self::MEMORY_LIMIT_BYTES,
            'started_at' => now()->toIso8601String(),
        ];

        $before = $this->catalogCounts();
        $baselineUsage = memory_get_usage(true);
        $baselinePeak = memory_get_peak_usage(true);

        try {
            DB::beginTransaction();

            // The probe process is isolated and short-lived. Grant the export
            // gate for this process only; no production Gate is changed.
            $admin = \App\User::query()->first();
            if ($admin === null) {
                $admin = new \App\User([
                    'full_name' => 'M14 Isolated Memory Probe',
                    'role_name' => 'admin',
                    'role_id' => 1,
                    'email' => 'm14-memory-probe@example.test',
                    'password' => 'x',
                    'status' => 'active',
                ]);
                $admin->id = 1;
            }
            \Illuminate\Support\Facades\Auth::login($admin);
            Gate::define('admin_iso_catalog_import_export', static fn () => true);

            $seeder = app(M12CatalogSeeder::class);
            $seeder->setContainer(app());
            $seeder->run();

            $afterSeed = $this->catalogCounts();

            $exchange = app(CatalogDefinitionExchangeService::class);
            $start = microtime(true);
            $format = null;
            $sectionCounts = [];

            for ($i = 0; $i < $exports; $i++) {
                $snapshot = $exchange->export();
                $format = $snapshot['format'] ?? null;
                if ($i === 0) {
                    foreach (['standards', 'editions', 'clauses', 'modules', 'field_groups', 'fields', 'lookups', 'validation_rules'] as $section) {
                        $sectionCounts[$section] = is_array($snapshot[$section] ?? null) ? count($snapshot[$section]) : 0;
                    }
                }
            }

            $seconds = microtime(true) - $start;
            $peak = memory_get_peak_usage(true);

            DB::rollBack();

            $afterRollback = $this->catalogCounts();
            $levelAfterRollback = DB::transactionLevel();

            // Isolation proves the rollback restored the exact pre-probe state.
            // A database that already contains the catalog is still valid: the
            // seeders are idempotent, so afterSeed == before is not a failure.
            $maintained = $afterRollback == $before && $levelAfterRollback === 0;
            $seedVisible = ($afterSeed['iso_catalog_fields'] ?? 0) >= 141
                && ($afterSeed['iso_catalog_standards'] ?? 0) >= 4
                && ($afterSeed['iso_catalog_validation_rules'] ?? 0) >= 28;

            $payload['ok'] = $peak <= self::MEMORY_LIMIT_BYTES && $maintained && $seedVisible;
            $payload += [
                'format' => $format,
                'section_counts' => $sectionCounts,
                'seconds' => round($seconds, 6),
                'baseline_usage_bytes' => $baselineUsage,
                'baseline_peak_bytes' => $baselinePeak,
                'peak_memory_bytes' => $peak,
                'peak_delta_bytes' => max(0, $peak - $baselinePeak),
                'within_threshold' => $peak <= self::MEMORY_LIMIT_BYTES,
                'seed_visible_in_transaction' => $seedVisible,
                'transaction_isolation' => [
                    'maintained' => $maintained,
                    'driver' => DB::connection()->getDriverName(),
                    'transaction_level_after_rollback' => $levelAfterRollback,
                    'counts_before' => $before,
                    'counts_after_seed' => $afterSeed,
                    'counts_after_rollback' => $afterRollback,
                ],
                'finished_at' => now()->toIso8601String(),
            ];

            $this->emit($payload);

            return $payload['ok'] ? 0 : 1;
        } catch (Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            $payload += [
                'ok' => false,
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'transaction_level_after_rollback' => DB::transactionLevel(),
            ];

            $this->emit($payload);

            return 1;
        }
    }

    /** @return array<string, int> */
    private function catalogCounts(): array
    {
        $counts = [];

        foreach ([
            'iso_catalog_standards',
            'iso_catalog_editions',
            'iso_catalog_clauses',
            'iso_catalog_modules',
            'iso_catalog_field_groups',
            'iso_catalog_fields',
            'iso_catalog_lookups',
            'iso_catalog_lookup_values',
            'iso_catalog_validation_rules',
        ] as $table) {
            $counts[$table] = Schema::hasTable($table) ? DB::table($table)->count() : -1;
        }

        return $counts;
    }

    /** @param array<string, mixed> $payload */
    private function emit(array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if ($this->option('json')) {
            $this->line('M14_MEMORY_PROBE_JSON=' . $json);

            return;
        }

        $this->line('M14 memory probe');
        $this->line('  PID:          ' . ($payload['pid'] ?? '-'));
        $this->line('  PHP:          ' . ($payload['php_version'] ?? '-'));
        $this->line('  Exports:      ' . ($payload['exports'] ?? '-'));
        $this->line('  Peak memory:  ' . number_format((int) ($payload['peak_memory_bytes'] ?? 0)) . ' bytes');
        $this->line('  Threshold:    ' . number_format(self::MEMORY_LIMIT_BYTES) . ' bytes');
        $this->line('  Within limit: ' . (!empty($payload['within_threshold']) ? 'yes' : 'no'));
        $this->line('  TX isolated:  ' . (!empty($payload['transaction_isolation']['maintained']) ? 'yes' : 'no'));
        $this->line('  JSON:         ' . $json);
    }
}

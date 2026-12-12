<?php

namespace Tests\Feature\M14;

use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * M14.4 P1-P5: performance and concurrency. Additive verification only.
 */
class M14CatalogPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private const MEMORY_LIMIT = 256 * 1024 * 1024;
    private const TIME_LIMIT_SECONDS = 30.0;

    private User $admin;
    private CatalogDefinitionExchangeService $exchange;

    /** @var array<string, array<string, mixed>> */
    private static array $measurements = [];

    protected function setUp(): void
    {
        parent::setUp();

        User::whereKey(1)->orWhere('email', 'm14-perf@example.test')->delete();
        $this->admin = User::forceCreate([
            'id' => 1, 'full_name' => 'M14 Performance', 'role_name' => 'admin', 'role_id' => 1,
            'email' => 'm14-perf@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time(),
        ]);
        Gate::define('admin_iso_catalog_import_export', fn (User $user) => (int) $user->id === 1);
        $this->actingAs($this->admin);
        $this->exchange = app(CatalogDefinitionExchangeService::class);
    }

    /** P1: export 5000+ records. */
    public function testP1LargeExport(): void
    {
        $this->insertModules(5000, 'p1_export');

        $this->resetPeakMemory();
        $start = microtime(true);
        $export = $this->exchange->export();
        $elapsed = microtime(true) - $start;
        $memory = memory_get_peak_usage(true);

        $this->assertGreaterThanOrEqual(5000, count($export['modules']));
        $this->assertSame(5000, count(array_filter($export['modules'], fn ($m) => str_starts_with((string) $m['technical_key'], 'p1_export_'))));
        $this->assertLessThan(self::TIME_LIMIT_SECONDS, $elapsed, 'P1 export must complete in <30s.');
        $this->assertLessThan(self::MEMORY_LIMIT, $memory, 'P1 export must remain <256 MB.');

        self::$measurements['P1'] = ['records' => 5000, 'seconds' => round($elapsed, 4), 'memory_bytes' => $memory];
        $this->writeBenchmarks();
    }

    /** P2: import 5000+ records. */
    public function testP2LargeImport(): void
    {
        $payload = $this->emptyBundle();
        $payload['modules'] = $this->moduleRows(5000, 'p2_import');
        $json = $this->encode($payload);

        $this->resetPeakMemory();
        $start = microtime(true);
        $counts = $this->exchange->import($json, $this->admin);
        $elapsed = microtime(true) - $start;
        $memory = memory_get_peak_usage(true);

        $this->assertSame(5000, $counts['modules']);
        $this->assertSame(5000, DB::table('iso_catalog_modules')->where('technical_key', 'like', 'p2_import_%')->count());
        $this->assertLessThan(self::TIME_LIMIT_SECONDS, $elapsed, 'P2 import must complete in <30s.');
        $this->assertLessThan(self::MEMORY_LIMIT, $memory, 'P2 import must remain <256 MB.');

        self::$measurements['P2'] = ['records' => 5000, 'seconds' => round($elapsed, 4), 'memory_bytes' => $memory];
        $this->writeBenchmarks();
    }

    /** P3: peak memory <256 MB for export/import. */
    public function testP3MemoryUsage(): void
    {
        // Export path with 5000 records.
        $this->insertModules(5000, 'p3_memory');
        $this->resetPeakMemory();
        $export = $this->exchange->export();
        $exportPeak = memory_get_peak_usage(true);
        $this->assertSame(5000, count(array_filter($export['modules'], fn ($m) => str_starts_with((string) $m['technical_key'], 'p3_memory_'))));
        $this->assertLessThan(self::MEMORY_LIMIT, $exportPeak, 'P3 export peak memory must remain <256 MB.');

        // Import path with 5000 records on an empty table.
        DB::table('iso_catalog_modules')->where('technical_key', 'like', 'p3_memory_%')->delete();
        $payload = $this->emptyBundle();
        $payload['modules'] = $this->moduleRows(5000, 'p3_import_memory');
        $json = $this->encode($payload);
        $this->resetPeakMemory();
        $this->exchange->import($json, $this->admin);
        $importPeak = memory_get_peak_usage(true);
        $this->assertLessThan(self::MEMORY_LIMIT, $importPeak, 'P3 import peak memory must remain <256 MB.');

        self::$measurements['P3'] = [
            'records' => 5000,
            'export_memory_bytes' => $exportPeak,
            'import_memory_bytes' => $importPeak,
            'memory_limit_bytes' => self::MEMORY_LIMIT,
        ];
        $this->writeBenchmarks();
    }

    /** P4: five concurrent exports, no data corruption. */
    public function testP4ConcurrentExport(): void
    {
        $worker = $this->workerPath();
        $tmp = $this->temporaryDirectory();
        $processes = [];
        $outputs = [];

        for ($i = 1; $i <= 5; $i++) {
            $out = $tmp . '/export-' . $i . '.json';
            $outputs[] = $out;
            $processes[] = $this->startWorker($worker, 'export', '', $out);
        }

        $snapshots = [];
        foreach ($processes as $index => $process) {
            $decoded = $this->awaitWorkerResult($process, $outputs[$index], 'export #' . ($index + 1));
            $this->assertFileExists($outputs[$index], 'Concurrent export must write its output file.');
            unset($decoded['exported_at']);
            $snapshots[] = $this->canonical($decoded);
        }

        $first = array_shift($snapshots);
        foreach ($snapshots as $snapshot) {
            $this->assertSame($first, $snapshot, 'Concurrent exports must return identical stable snapshots.');
        }

        self::$measurements['P4'] = ['concurrent_exports' => 5, 'data_corruption' => false];
        $this->writeBenchmarks();
    }

    /** P5: five concurrent imports, transaction isolation. */
    public function testP5ConcurrentImport(): void
    {
        $worker = $this->workerPath();
        $tmp = $this->temporaryDirectory();
        $processes = [];
        $outputs = [];

        for ($i = 1; $i <= 5; $i++) {
            $payload = $this->emptyBundle();
            $payload['modules'][] = [
                'technical_key' => 'concurrent_module_' . $i,
                'name' => ['en' => 'Concurrent ' . $i],
                'description' => ['en' => 'Concurrent import'],
                'is_active' => true,
            ];
            $in = $tmp . '/import-' . $i . '.json';
            $out = $tmp . '/import-result-' . $i . '.json';
            file_put_contents($in, $this->encode($payload));
            $outputs[] = $out;

            $processes[] = $this->startWorker($worker, 'import', $in, $out);
        }

        foreach ($processes as $index => $process) {
            $result = $this->awaitWorkerResult($process, $outputs[$index], 'import #' . ($index + 1));
            $this->assertFileExists($outputs[$index], 'Concurrent import must write its result file.');
            $this->assertSame(1, $result['modules'] ?? null, 'Each concurrent disjoint import must commit one module.');
        }

        $verifyOut = $tmp . '/verify.json';
        $verify = $this->startWorker($worker, 'count-prefix', 'concurrent_module_', $verifyOut);
        $result = $this->awaitWorkerResult($verify, $verifyOut, 'count-prefix');
        $this->assertSame(5, $result['count'], 'No concurrent import may lose another import\'s committed rows.');

        // Clean up committed rows created by separate OS processes.
        $cleanupOut = $tmp . '/cleanup.json';
        $cleanup = $this->startWorker($worker, 'delete-prefix', 'concurrent_module_', $cleanupOut);
        $this->awaitWorkerResult($cleanup, $cleanupOut, 'delete-prefix');

        self::$measurements['P4'] = self::$measurements['P4'] ?? [];
        self::$measurements['P5'] = ['concurrent_imports' => 5, 'transaction_isolation' => true, 'committed_modules' => 5];
        $this->writeBenchmarks();
    }

    private function startWorker(string $worker, string $mode, string $input, string $output): Process
    {
        $process = new Process(
            [$this->phpBinary(), $worker, $mode, $input, $output],
            base_path(),
            $this->childEnvironment(),
            null,
            120.0
        );
        $process->start();

        return $process;
    }

    /**
     * Wait for a worker and return its decoded result.
     *
     * A subprocess failure is reported immediately with its exit code, command,
     * stderr and any diagnostic payload the worker managed to write. The parent
     * never discovers a failure indirectly by reading a missing output file.
     *
     * @return array<string, mixed>
     */
    private function awaitWorkerResult(Process $process, string $outputPath, string $label): array
    {
        $process->wait();
        $exit = $process->getExitCode();
        $stdout = trim($process->getOutput());
        $stderr = trim($process->getErrorOutput());

        if ($exit !== 0) {
            throw new RuntimeException(sprintf(
                "%s worker failed with exit code %s.\nCommand: %s\nSTDERR: %s\nSTDOUT: %s%s",
                $label,
                $exit === null ? 'null' : (string) $exit,
                $process->getCommandLine(),
                $stderr !== '' ? $stderr : '(empty)',
                $stdout !== '' ? $stdout : '(empty)',
                $this->workerDiagnostic($outputPath)
            ));
        }

        if (!is_file($outputPath)) {
            throw new RuntimeException(sprintf(
                "%s worker exited 0 but did not create its output file %s.\nCommand: %s\nSTDERR: %s\nSTDOUT: %s",
                $label,
                $outputPath,
                $process->getCommandLine(),
                $stderr !== '' ? $stderr : '(empty)',
                $stdout !== '' ? $stdout : '(empty)'
            ));
        }

        $contents = file_get_contents($outputPath);
        if ($contents === false || $contents === '') {
            throw new RuntimeException(sprintf(
                '%s worker produced an empty or unreadable output file %s.',
                $label,
                $outputPath
            ));
        }

        $decoded = json_decode($contents, true);
        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf(
                '%s worker produced invalid JSON in %s: %s',
                $label,
                $outputPath,
                json_last_error_msg()
            ));
        }

        if (isset($decoded['error'])) {
            throw new RuntimeException(sprintf(
                '%s worker reported an error: %s',
                $label,
                (string) $decoded['error']
            ));
        }

        return $decoded;
    }

    private function workerDiagnostic(string $outputPath): string
    {
        if (!is_file($outputPath)) {
            return "\nWorker output: (not created)";
        }

        $contents = (string) file_get_contents($outputPath);
        if ($contents === '') {
            return "\nWorker output: (empty)";
        }

        return "\nWorker output: " . $contents;
    }

    private function phpBinary(): string
    {
        return PHP_BINARY !== '' ? PHP_BINARY : 'php';
    }

    /** @return array<string, mixed> */
    private function emptyBundle(): array
    {
        return [
            'format' => CatalogDefinitionExchangeService::FORMAT,
            'schema_version' => CatalogDefinitionExchangeService::SCHEMA_VERSION,
            'standards' => [], 'editions' => [], 'clauses' => [], 'modules' => [],
            'field_groups' => [], 'fields' => [], 'lookups' => [], 'validation_rules' => [],
            'dependencies' => [], 'field_dependencies' => [],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function moduleRows(int $count, string $prefix): array
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'technical_key' => $prefix . '_' . $i,
                'name' => ['en' => 'Performance module ' . $i, 'ar' => 'وحدة', 'el' => 'Ενότητα'],
                'description' => ['en' => 'Large catalog performance verification.'],
                'is_active' => true,
            ];
        }

        return $rows;
    }

    private function insertModules(int $count, string $prefix): void
    {
        $now = now();
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'technical_key' => $prefix . '_' . $i,
                'name' => json_encode(['en' => 'Performance module ' . $i], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'description' => json_encode(['en' => 'Large catalog performance verification.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (count($rows) === 500) {
                DB::table('iso_catalog_modules')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) DB::table('iso_catalog_modules')->insert($rows);
    }

    /** @param array<string, mixed> $value */
    private function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @param mixed $value @return mixed */
    private function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (array_is_list($value)) return array_map(fn ($v) => $this->canonical($v), $value);
        ksort($value);
        foreach ($value as $key => $item) $value[$key] = $this->canonical($item);
        return $value;
    }

    private function resetPeakMemory(): void
    {
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
    }

    /** @return array<string, string> */
    private function childEnvironment(): array
    {
        $mysql = (array) config('database.connections.mysql');
        return [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key', ''),
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) ($mysql['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string) ($mysql['port'] ?? 3306),
            'DB_DATABASE' => (string) ($mysql['database'] ?? (getenv('DB_DATABASE') ?: 'rocket_test')),
            'DB_USERNAME' => (string) ($mysql['username'] ?? 'root'),
            'DB_PASSWORD' => (string) ($mysql['password'] ?? ''),
            'DB_SOCKET' => (string) ($mysql['unix_socket'] ?? ''),
            'CACHE_DRIVER' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];
    }

    private function temporaryDirectory(): string
    {
        $dir = storage_path('app/m14_4_concurrency_' . bin2hex(random_bytes(6)));
        File::makeDirectory($dir, 0755, true, true);
        return $dir;
    }

    private function workerPath(): string
    {
        $path = storage_path('app/m14_4_catalog_worker.php');
        $code = <<<'PHP'
<?php
declare(strict_types=1);

/**
 * M14.4 concurrency worker.
 *
 * Runs one catalog operation in its own OS process, writes the result
 * atomically, and reports every failure through the exit code and stderr.
 * The parent test never infers a failure from a missing output file.
 */

$mode = $argv[1] ?? 'export';
$input = $argv[2] ?? '';
$output = $argv[3] ?? '';
$finished = false;

function m14_atomic_write(string $path, string $contents): void
{
    if ($path === '') {
        return;
    }

    $directory = dirname($path);
    if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create output directory: ' . $directory);
    }

    $temporary = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    $handle = fopen($temporary, 'wb');
    if ($handle === false) {
        throw new RuntimeException('Unable to open temporary output file: ' . $temporary);
    }

    try {
        $written = fwrite($handle, $contents);
        if ($written === false || $written !== strlen($contents)) {
            throw new RuntimeException('Short write to temporary output file: ' . $temporary);
        }
        fflush($handle);
        if (function_exists('fsync')) {
            @fsync($handle);
        }
    } finally {
        fclose($handle);
    }

    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('Unable to atomically move output into place: ' . $path);
    }
}

register_shutdown_function(static function () use (&$finished, $output, $mode): void {
    if ($finished) {
        return;
    }

    $error = error_get_last();
    if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }

    $payload = json_encode([
        'error' => $error['message'],
        'class' => 'FatalError',
        'file' => $error['file'],
        'line' => $error['line'],
        'mode' => $mode,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    try {
        m14_atomic_write($output, (string) $payload);
    } catch (Throwable $ignored) {
        // Nothing else can be reported from a shutdown handler.
    }
});

try {
    require __DIR__ . '/../../vendor/autoload.php';
    $app = require __DIR__ . '/../../bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    // The child must use exactly the database selected by the test, even when
    // the application ships a cached config. Inherited environment variables
    // alone are not sufficient: `config:cache` freezes database.* at build time.
    $config = $app['config'];
    $config->set('database.default', 'mysql');
    $config->set('database.connections.mysql.host', getenv('DB_HOST') ?: '127.0.0.1');
    $config->set('database.connections.mysql.port', getenv('DB_PORT') ?: '3306');
    $config->set('database.connections.mysql.database', getenv('DB_DATABASE') ?: 'rocket_test');
    $config->set('database.connections.mysql.username', getenv('DB_USERNAME') ?: 'root');
    $config->set('database.connections.mysql.password', getenv('DB_PASSWORD') ?: '');
    $socket = getenv('DB_SOCKET');
    if ($socket !== false && $socket !== '') {
        $config->set('database.connections.mysql.unix_socket', $socket);
    }
    $config->set('cache.default', 'array');
    $config->set('session.driver', 'array');
    $config->set('queue.default', 'sync');
    Illuminate\Support\Facades\DB::purge('mysql');

    Illuminate\Support\Facades\Gate::define('admin_iso_catalog_import_export', static fn () => true);
    $user = new App\User();
    $user->id = 1;
    $app['auth']->setUser($user);
    $service = $app->make(App\Services\IsoCatalog\CatalogDefinitionExchangeService::class);

    if ($mode === 'export') {
        $result = $service->export();
    } elseif ($mode === 'import') {
        $result = $service->import((string) file_get_contents($input), $user);
    } elseif ($mode === 'count-prefix') {
        $result = ['count' => Illuminate\Support\Facades\DB::table('iso_catalog_modules')->where('technical_key', 'like', $input . '%')->count()];
    } elseif ($mode === 'delete-prefix') {
        $result = ['deleted' => Illuminate\Support\Facades\DB::table('iso_catalog_modules')->where('technical_key', 'like', $input . '%')->delete()];
    } else {
        throw new RuntimeException('Unknown worker mode: ' . $mode);
    }

    m14_atomic_write($output, (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $finished = true;
    exit(0);
} catch (Throwable $e) {
    $payload = json_encode([
        'error' => $e->getMessage(),
        'class' => get_class($e),
        'mode' => $mode,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    try {
        m14_atomic_write($output, (string) $payload);
    } catch (Throwable $writeFailure) {
        fwrite(STDERR, 'Unable to write worker error payload: ' . $writeFailure->getMessage() . "\n");
    }

    $finished = true;
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
}
PHP;
        file_put_contents($path, $code);
        return $path;
    }

    private function writeBenchmarks(): void
    {
        $path = storage_path('app/m14_4_performance_measurements.json');
        $existing = [];
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            $existing = is_array($decoded) ? $decoded : [];
        }
        $measurements = array_merge($existing, self::$measurements);
        file_put_contents($path, json_encode($measurements, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}

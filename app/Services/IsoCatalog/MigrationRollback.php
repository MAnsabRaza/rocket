<?php

namespace App\Services\IsoCatalog;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * M14.1 rollback procedure.
 *
 * dryRun() inspects and verifies a dump without changing anything. rollback()
 * refuses unless the caller passes an explicit confirmation and the backup has
 * a matching SHA-256 sidecar. verify() checks that the expected legacy tables
 * are present after a restore.
 */
class MigrationRollback
{
    private const REQUIRED_TABLES = [
        'iso_overlays',
        'iso_overlay_versions',
        'iso_overlay_items',
        'iso_overlay_assignments',
        'iso_content_workflows',
        'iso_content_checklists',
        'iso_content_kpis',
        'iso_content_risks',
        'iso_content_forms',
    ];

    public function __construct(
        private ?Closure $restorer = null,
        private ?PreMigrationBackup $backup = null,
        private ?string $connection = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function dryRun(string $backupFile): array
    {
        $path = $this->resolve($backupFile);
        $warnings = [];

        if ($path === null) {
            return [
                'backup_file' => $backupFile,
                'exists' => false,
                'size_bytes' => 0,
                'checksum_sha256' => null,
                'checksum_verified' => false,
                'statement_count' => 0,
                'table_count' => 0,
                'tables' => [],
                'warnings' => ['Backup file does not exist.'],
                'would_restore' => false,
                'estimated_seconds' => 0,
            ];
        }

        $size = (int) filesize($path);
        $checksum = $this->backup()->checksum($path);
        $checksumVerified = $this->backup()->verify($path);
        if (!$checksumVerified) {
            $warnings[] = 'The SHA-256 sidecar is missing or does not match; the backup is not safe to restore.';
        }

        $sql = (string) file_get_contents($path);
        if ($size === 0 || trim($sql) === '') {
            $warnings[] = 'The backup file is empty.';
        }
        if (!str_contains($sql, '-- Dump completed')) {
            $warnings[] = 'The dump-completed marker is missing; the dump may be truncated.';
        }

        $tables = $this->tablesIn($sql);
        $missing = array_values(array_diff(self::REQUIRED_TABLES, $tables));
        if ($missing !== []) {
            $warnings[] = 'The backup does not contain: ' . implode(', ', $missing);
        }

        return [
            'backup_file' => $path,
            'exists' => true,
            'size_bytes' => $size,
            'checksum_sha256' => $checksum,
            'checksum_verified' => $checksumVerified,
            'statement_count' => preg_match_all('/;\s*$/m', $sql) ?: 0,
            'table_count' => count($tables),
            'tables' => $tables,
            'warnings' => $warnings,
            'would_restore' => $size > 0 && $checksumVerified && $missing === [],
            'estimated_seconds' => max(1, (int) ceil(($size / 1048576) * 2)),
        ];
    }

    /**
     * Restore a verified backup. The default is refusal: $confirm must be true.
     */
    public function rollback(string $backupFile, bool $confirm = false): bool
    {
        if (!$confirm) {
            throw new RuntimeException('Rollback refused: explicit confirmation is required.');
        }

        $dry = $this->dryRun($backupFile);
        if (!($dry['would_restore'] ?? false)) {
            throw new RuntimeException('Rollback refused: ' . implode(' ', $dry['warnings'] ?? ['the backup did not pass verification.']));
        }

        if ($this->restorer !== null) {
            ($this->restorer)($dry['backup_file']);

            return true;
        }

        $this->runMysqlRestore((string) $dry['backup_file']);

        return true;
    }

    /**
     * Verify that the legacy tables exist after a restore.
     */
    public function verify(): bool
    {
        $connectionName = $this->connection ?: config('database.default');
        $connection = DB::connection($connectionName);
        $schema = $connection->getSchemaBuilder();

        foreach (self::REQUIRED_TABLES as $table) {
            if (!$schema->hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Generate a runnable SQL rollback script that sources the verified dump.
     * Returns the script path.
     */
    public function generateScript(string $backupFile): string
    {
        $path = $this->resolve($backupFile);
        if ($path === null) {
            throw new RuntimeException("Backup file not found: {$backupFile}");
        }

        $directory = storage_path(config('iso_catalog_migration.backup_path', 'app/backups') . '/rollback');
        File::ensureDirectoryExists($directory, 0775, true);
        $script = $directory . DIRECTORY_SEPARATOR . 'rollback_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql';
        $quoted = str_replace("'", "''", $path);
        $connectionName = $this->connection ?: config('database.default');
        $database = (string) config("database.connections.{$connectionName}.database", '');

        $contents = "-- M14.1 rollback script\n"
            . "-- Generated: " . now()->toIso8601String() . "\n"
            . "-- Backup: {$path}\n"
            . "-- Database: {$database}\n"
            . "-- Run with: mysql --defaults-extra-file=/secure/client.cnf {$database} < this-file\n"
            . "-- The mysql client executes the following client command:\n"
            . "SOURCE '{$quoted}';\n";

        file_put_contents($script, $contents, LOCK_EX);

        return $script;
    }

    /** @return array<int, string> */
    public function tablesIn(string $sql): array
    {
        $tables = [];
        if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $sql, $matches)) {
            $tables = array_values(array_unique($matches[1]));
        }
        sort($tables);

        return $tables;
    }

    /** @return array<int, string> */
    public function requiredTables(): array
    {
        return self::REQUIRED_TABLES;
    }

    private function resolve(string $backupFile): ?string
    {
        $path = realpath($backupFile);
        if ($path === false || !is_file($path)) {
            return null;
        }

        return $path;
    }

    private function runMysqlRestore(string $backupFile): void
    {
        $connectionName = $this->connection ?: config('database.default');
        $config = (array) config("database.connections.{$connectionName}", []);
        $driver = (string) ($config['driver'] ?? '');
        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException("Rollback supports MySQL/MariaDB connections; {$connectionName} uses {$driver}.");
        }

        $cnf = tempnam(sys_get_temp_dir(), 'm14_mysql_');
        if ($cnf === false) {
            throw new RuntimeException('Unable to create a temporary MySQL option file.');
        }

        $password = (string) ($config['password'] ?? '');
        $password = str_replace(['\\', '"'], ['\\\\', '\\"'], $password);
        $contents = "[client]\n"
            . 'user=' . (string) ($config['username'] ?? '') . "\n"
            . 'password="' . $password . "\"\n"
            . 'host=' . (string) ($config['host'] ?? '127.0.0.1') . "\n"
            . 'port=' . (string) ($config['port'] ?? '3306') . "\n";
        file_put_contents($cnf, $contents, LOCK_EX);
        @chmod($cnf, 0600);

        $stream = fopen($backupFile, 'rb');
        if ($stream === false) {
            @unlink($cnf);
            throw new RuntimeException("Unable to read backup file: {$backupFile}");
        }

        try {
            $process = new Process([
                'mysql',
                '--defaults-extra-file=' . $cnf,
                (string) ($config['database'] ?? ''),
            ]);
            $process->setTimeout(1800);
            $process->setInput($stream);
            $process->run();

            if (!$process->isSuccessful()) {
                $error = trim($process->getErrorOutput()) ?: trim($process->getOutput());
                throw new RuntimeException('mysql restore failed: ' . ($error !== '' ? $error : 'unknown error'));
            }
        } finally {
            fclose($stream);
            @unlink($cnf);
        }
    }

    private function backup(): PreMigrationBackup
    {
        return $this->backup ??= new PreMigrationBackup();
    }
}

<?php

namespace App\Services\IsoCatalog;

use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * M14.1 pre-migration backup.
 *
 * Creates a full mysqldump of the requested database under storage/app/backups
 * and writes a SHA-256 sidecar so the file can be verified later. The dumper is
 * injectable so tests never shell out to a real database.
 *
 * R5: a backup must exist and verify before any real migration/rollback.
 */
class PreMigrationBackup
{
    public function __construct(
        private ?Closure $dumper = null,
        private ?string $basePath = null,
    ) {}

    /**
     * Create a backup and return its absolute path. The SHA-256 sidecar is
     * written next to it as {file}.sha256.
     */
    public function backup(string $database, ?string $connection = null): string
    {
        $sql = $this->dump($database, $connection);

        return $this->backupFromSql($database, $sql);
    }

    /**
     * Store an already-produced SQL dump (useful for an approved external dump
     * or for deterministic tests) and return the absolute path.
     */
    public function backupFromSql(string $database, string $sql): string
    {
        if (trim($sql) === '') {
            throw new RuntimeException('Refusing to write an empty pre-migration backup.');
        }

        $directory = $this->directory();
        File::ensureDirectoryExists($directory, 0775, true);

        $base = $this->safeDatabaseName($database) . '_' . date('Ymd_His');
        $path = $directory . DIRECTORY_SEPARATOR . $base . '.sql';
        $counter = 1;
        while (is_file($path)) {
            $path = $directory . DIRECTORY_SEPARATOR . $base . '_' . $counter . '.sql';
            $counter++;
        }

        if (file_put_contents($path, $sql, LOCK_EX) === false) {
            throw new RuntimeException("Unable to write the pre-migration backup at {$path}");
        }

        $checksum = $this->checksum($path);
        file_put_contents($path . '.sha256', $checksum . '  ' . basename($path) . PHP_EOL, LOCK_EX);

        return $path;
    }

    public function checksum(string $path): string
    {
        if (!is_file($path)) {
            throw new RuntimeException("Backup file not found: {$path}");
        }

        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException("Unable to checksum backup file: {$path}");
        }

        return $hash;
    }

    /**
     * True when the backup exists, is non-empty, and its SHA-256 sidecar matches.
     */
    public function verify(string $path): bool
    {
        if (!is_file($path) || filesize($path) === 0) {
            return false;
        }

        $sidecar = $path . '.sha256';
        if (!is_file($sidecar)) {
            return false;
        }

        $recorded = trim((string) file_get_contents($sidecar));
        $recorded = trim(explode(' ', $recorded)[0] ?? '');

        return $recorded !== '' && hash_equals($recorded, $this->checksum($path));
    }

    /**
     * @return array<int, array{path:string,size:int,checksum:?string,verified:bool,created_at:string}>
     */
    public function listBackups(): array
    {
        $directory = $this->directory();
        if (!is_dir($directory)) {
            return [];
        }

        $files = glob($directory . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        $rows = [];
        foreach ($files as $file) {
            $rows[] = [
                'path' => $file,
                'size' => (int) filesize($file),
                'checksum' => is_file($file . '.sha256') ? $this->checksum($file) : null,
                'verified' => $this->verify($file),
                'created_at' => date('Y-m-d H:i:s', (int) filemtime($file)),
            ];
        }
        usort($rows, fn (array $a, array $b) => strcmp($b['created_at'], $a['created_at']));

        return $rows;
    }

    public function directory(): string
    {
        return $this->basePath ?: storage_path(config('iso_catalog_migration.backup_path', 'app/backups'));
    }

    private function dump(string $database, ?string $connection): string
    {
        if ($this->dumper !== null) {
            $result = ($this->dumper)($database, $connection);
            if (!is_string($result)) {
                throw new RuntimeException('The injected backup dumper must return a SQL string.');
            }

            return $result;
        }

        return $this->runMysqldump($database, $connection);
    }

    private function runMysqldump(string $database, ?string $connection): string
    {
        $connectionName = $connection ?: config('database.default');
        $config = (array) config("database.connections.{$connectionName}", []);
        $driver = (string) ($config['driver'] ?? '');
        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException("Pre-migration backup supports MySQL/MariaDB connections; {$connectionName} uses {$driver}.");
        }

        $cnf = tempnam(sys_get_temp_dir(), 'm14_mysqldump_');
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

        try {
            $process = new Process([
                'mysqldump',
                '--defaults-extra-file=' . $cnf,
                '--single-transaction',
                '--quick',
                $database,
            ]);
            $process->setTimeout(900);
            $process->run();

            if (!$process->isSuccessful()) {
                $error = trim($process->getErrorOutput()) ?: trim($process->getOutput());
                throw new RuntimeException('mysqldump failed: ' . ($error !== '' ? $error : 'unknown error'));
            }

            $sql = $process->getOutput();
            if ($sql === '') {
                throw new RuntimeException('mysqldump produced an empty backup.');
            }

            return $sql;
        } finally {
            @unlink($cnf);
        }
    }

    private function safeDatabaseName(string $database): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $database);

        return trim((string) $safe, '._-') ?: 'database';
    }
}

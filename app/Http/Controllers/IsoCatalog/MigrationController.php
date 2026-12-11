<?php

namespace App\Http\Controllers\IsoCatalog;

use App\Http\Controllers\Controller;
use App\Services\IsoCatalog\LegacyDataClassifier;
use App\Services\IsoCatalog\MigrationDryRun;
use App\Services\IsoCatalog\MigrationRollback;
use App\Services\IsoCatalog\PreMigrationBackup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * M14.1 migration utilities admin surface.
 *
 * The page is read-only by default. The only data-changing action is an
 * explicitly confirmed rollback; dry-run, classification and backup never
 * mutate legacy records. Every action is gated by admin_iso_catalog_migrate.
 */
class MigrationController extends Controller
{
    public function __construct(
        private LegacyDataClassifier $classifier,
        private MigrationDryRun $dryRun,
        private PreMigrationBackup $backup,
        private MigrationRollback $rollback,
    ) {}

    public function index(Request $request)
    {
        Gate::authorize('admin_iso_catalog_migrate');

        $report = null;
        $error = null;
        try {
            $report = $this->classifier->classify();
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        if ($request->expectsJson()) {
            return $report !== null
                ? response()->json($report)
                : response()->json(['error' => $error], 500);
        }

        return view('iso-catalog.migration.index', [
            'report' => $report,
            'error' => $error,
        ]);
    }

    public function dryRun(Request $request)
    {
        Gate::authorize('admin_iso_catalog_migrate');

        $payload = $request->input('records');
        $records = [];
        $parseError = null;

        if (is_string($payload) && trim($payload) !== '') {
            $decoded = json_decode($payload, true);
            if (!is_array($decoded)) {
                $parseError = 'The records payload must be a JSON array of legacy records.';
            } else {
                $records = $decoded;
            }
        } elseif (is_array($payload)) {
            $records = $payload;
        }

        $result = $parseError === null ? $this->dryRun->run($records) : null;

        if ($request->expectsJson()) {
            return $parseError === null
                ? response()->json($result)
                : response()->json(['error' => $parseError], 422);
        }

        return view('iso-catalog.migration.dry-run', [
            'result' => $result,
            'payload' => is_string($payload) ? $payload : '',
            'error' => $parseError,
        ]);
    }

    public function backup(Request $request)
    {
        Gate::authorize('admin_iso_catalog_migrate');

        $connectionName = config('database.default');
        $configuredDatabase = (string) config("database.connections.{$connectionName}.database", '');
        $database = (string) $request->input('database', $configuredDatabase);

        if ($database === '' || $database !== $configuredDatabase) {
            $message = 'Only the application database configured for this connection can be backed up from this screen.';
            if ($request->expectsJson()) {
                return response()->json(['error' => $message], 422);
            }

            return back()->withErrors(['database' => $message]);
        }

        try {
            $path = $this->backup->backup($database, $connectionName);
            $result = [
                'path' => $path,
                'size' => (int) filesize($path),
                'checksum' => $this->backup->checksum($path),
                'verified' => $this->backup->verify($path),
            ];
            $error = null;
        } catch (Throwable $e) {
            $result = null;
            $error = $e->getMessage();
        }

        if ($request->expectsJson()) {
            return $error === null
                ? response()->json($result)
                : response()->json(['error' => $error], 500);
        }

        return view('iso-catalog.migration.backup', [
            'result' => $result,
            'error' => $error,
            'database' => $database,
            'history' => $this->backup->listBackups(),
        ]);
    }

    public function rollback(Request $request)
    {
        Gate::authorize('admin_iso_catalog_migrate');

        $requested = (string) $request->input('backup_file', '');
        $file = $requested !== '' ? $this->backup->directory() . DIRECTORY_SEPARATOR . basename($requested) : '';

        $dry = null;
        $done = false;
        $verified = null;
        $error = null;

        if ($file !== '' && is_file($file)) {
            try {
                $dry = $this->rollback->dryRun($file);
                if ($request->input('confirm') === 'ROLLBACK') {
                    $done = $this->rollback->rollback($file, true);
                    $verified = $this->rollback->verify();
                }
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        } elseif ($requested !== '') {
            $error = 'The selected backup file was not found in the application backup directory.';
        }

        if ($request->expectsJson()) {
            return response()->json([
                'dry_run' => $dry,
                'rolled_back' => $done,
                'verified' => $verified,
                'error' => $error,
            ], $error !== null ? 500 : 200);
        }

        return view('iso-catalog.migration.rollback', [
            'dry' => $dry,
            'done' => $done,
            'verified' => $verified,
            'error' => $error,
            'history' => $this->backup->listBackups(),
            'required_tables' => $this->rollback->requiredTables(),
        ]);
    }
}

<?php

namespace App\Services\FlinkISO\ReferenceData;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves where the legacy FlinkISO reference masters (departments, processes)
 * live. The original CakePHP application owns these tables on the read-only
 * `flinkiso` connection, while local/test environments may only have the minimal
 * tables created in the application database.
 */
class ReferenceTableResolver
{
    private const LEGACY_TABLES = ['departments', 'processes'];

    /** @var array<string, string> */
    private static array $resolved = [];

    public function connectionFor(string $table): string
    {
        $default = (string) config('database.default');

        if (!in_array($table, self::LEGACY_TABLES, true)) {
            return $default;
        }

        // Tests create deterministic reference tables in the application database.
        if (app()->runningUnitTests()) {
            return $default;
        }

        if (array_key_exists($table, self::$resolved)) {
            return self::$resolved[$table];
        }

        $connection = $default;
        if ((string) config('database.connections.flinkiso.database') !== '') {
            try {
                if (Schema::connection('flinkiso')->hasTable($table)) {
                    $connection = 'flinkiso';
                }
            } catch (\Throwable $e) {
                // Legacy database unavailable: fall back to the application database.
            }
        }

        return self::$resolved[$table] = $connection;
    }

    public function schema(string $table): SchemaBuilder
    {
        return Schema::connection($this->connectionFor($table));
    }

    public function table(string $table): QueryBuilder
    {
        return DB::connection($this->connectionFor($table))->table($table);
    }
}

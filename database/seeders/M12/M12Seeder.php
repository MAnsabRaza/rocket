<?php

namespace Database\Seeders\M12;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Shared behaviour for the M12.2 catalog seeders.
 *
 * Every seeder is idempotent, transactional and fails loudly when the frozen
 * dataset count is not what the M11 specification requires.
 */
abstract class M12Seeder extends Seeder
{
    /** Ordered list of seeders executed by the master seeder (used by S2). */
    public static array $executionLog = [];

    protected function enter(): void
    {
        self::$executionLog[] = static::class;
    }

    protected function expect(string $table, int $expected, array $where = []): void
    {
        $count = DB::table($table)->where($where)->count();
        if ($count !== $expected) {
            throw new RuntimeException(static::class . ": expected {$expected} rows in {$table}, found {$count}.");
        }
    }

    protected function report(string $label, int $created, int $updated): void
    {
        $message = sprintf('%s: created=%d updated=%d', $label, $created, $updated);
        if ($this->command) {
            $this->command->info($message);
        } else {
            logger()->info($message);
        }
    }

    protected static function humanize(string $key): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $key));
    }

    /** Recursively sort associative arrays so the snapshot hash is stable. */
    protected static function canonical(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(fn ($item) => is_array($item) ? static::canonical($item) : $item, $value);
        }
        ksort($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = static::canonical($item);
            }
        }
        return $value;
    }

    protected static function canonicalJson(array $value): string
    {
        return json_encode(static::canonical($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    protected static function decodeJson($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }
}

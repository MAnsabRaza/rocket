<?php

namespace Database\Seeders\M12;

use RuntimeException;

/**
 * Verifies the Greek translation contract for the 422 keys reserved in M12.2
 * and translated in M12.7: every frozen manifest key must be PRESENT in
 * `lang/el/flinkiso.php` with a non-empty Greek value. Existing keys are never
 * touched.
 */
class GreekReservationSeeder extends M12Seeder
{
    public const RESERVED = 422;

    public function run(): void
    {
        $this->enter();
        $this->verify();
    }

    public function verify(): void
    {
        $manifestPath = base_path('docs/M11_Greek_Coverage_Manifest_v1.4.1.csv');
        $filePath = base_path('lang/el/flinkiso.php');
        if (!is_file($manifestPath)) throw new RuntimeException('Greek manifest is missing.');
        if (!is_file($filePath)) throw new RuntimeException('Greek translation file is missing.');

        $handle = fopen($manifestPath, 'rb');
        $headers = fgetcsv($handle);
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        $expected = [];
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            if (($row['status'] ?? '') === 'required_before_M12' && str_starts_with((string) $row['key'], 'flinkiso.')) {
                $expected[] = (string) $row['key'];
            }
        }
        fclose($handle);

        $tree = require $filePath;
        if (!is_array($tree)) throw new RuntimeException('Greek translation file is not a translation array.');
        $flat = [];
        self::flatten($tree, 'flinkiso', $flat);

        sort($expected);
        if (count($expected) !== self::RESERVED) throw new RuntimeException('Expected ' . self::RESERVED . ' frozen Greek keys.');

        $missing = [];
        $empty = [];
        foreach ($expected as $key) {
            if (!array_key_exists($key, $flat)) { $missing[] = $key; continue; }
            if (trim((string) $flat[$key]) === '') $empty[] = $key;
        }
        if ($missing || $empty) {
            throw new RuntimeException('Greek translation incomplete. missing=' . implode(',', $missing) . ' empty=' . implode(',', $empty));
        }

        $extra = array_values(array_diff(array_keys($flat), $expected));
        // M13.2 flagged addition: flinkiso.validation.calculated_value (VR-028)
        // Not in frozen manifest, but translated in M13.4
        // Allowed as controlled scope extension
        $extra = array_values(array_diff($extra, [
            'flinkiso.validation.calculated_value',
            // M13.4 translated keys already present in the frozen manifest as not_required_*.
            'flinkiso.validation.currency',
            'flinkiso.validation.max_length_255',
            'flinkiso.validation.min_max',
            'flinkiso.validation.percentage',
            'flinkiso.validation.phone',
            'flinkiso.validation.url',
        ]));
        sort($extra);
        if ($extra) throw new RuntimeException('Unexpected Greek keys outside the frozen manifest: ' . implode(',', $extra));
    }

    private static function flatten(array $node, string $prefix, array &$out): void
    {
        foreach ($node as $key => $value) {
            $path = $prefix . '.' . $key;
            if (is_array($value)) self::flatten($value, $path, $out);
            elseif (is_string($value)) $out[$path] = $value;
        }
    }
}

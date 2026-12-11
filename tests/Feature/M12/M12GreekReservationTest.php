<?php

namespace Tests\Feature\M12;

use Tests\FlinkISOHelpers\GreekKeyChecksumCalculator;
use Tests\TestCase;

/** M12.2/M12.7 Greek keys: 422 manifest keys translated; existing Greek keys unchanged. */
class M12GreekReservationTest extends TestCase
{
    public function testExactly422ManifestKeysHaveGreekValues(): void
    {
        $tree = require base_path('lang/el/flinkiso.php');
        $flat = [];
        self::flatten($tree, 'flinkiso', $flat);
        // M13.4 additive translations are not part of M12's frozen 422-key baseline.
        $flat = array_diff_key($flat, array_fill_keys(self::m13_4AddedKeys(), true));
        $this->assertCount(422, $flat);
        foreach ($flat as $key => $value) $this->assertNotSame('', trim($value), $key);
    }

    public function testReservedKeysMatchFrozenManifest(): void
    {
        $tree = require base_path('lang/el/flinkiso.php');
        $flat = [];
        self::flatten($tree, 'flinkiso', $flat);
        $actual = array_values(array_diff(array_keys($flat), self::m13_4AddedKeys()));
        sort($actual);

        $expected = [];
        $handle = fopen(base_path('docs/M11_Greek_Coverage_Manifest_v1.4.1.csv'), 'rb');
        $headers = fgetcsv($handle);
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            if (($row['status'] ?? '') === 'required_before_M12' && trim((string) ($row['el'] ?? '')) === '' && str_starts_with((string) $row['key'], 'flinkiso.')) $expected[] = (string) $row['key'];
        }
        fclose($handle);
        sort($expected);
        $this->assertCount(422, $expected);
        $this->assertSame($expected, $actual);
    }

    public function testExistingGreekKeysUnchanged(): void
    {
        $baseline = json_decode((string) file_get_contents(base_path('tests/fixtures/flinkiso_m11_greek_baseline.json')), true);
        $entries = GreekKeyChecksumCalculator::snapshot()['entries'];
        // M12.7 translated the 422 reserved keys; verify the PRE-EXISTING entries only.
        $tree = require base_path('lang/el/flinkiso.php');
        $flat = [];
        self::flatten($tree, 'flinkiso', $flat);
        $existing = array_diff_key($entries, array_fill_keys(array_keys($flat), true));
        ksort($existing, SORT_STRING);
        $this->assertSame($baseline['key_count'], count($existing));
        $this->assertSame($baseline['sha256'], hash('sha256', json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
    }

    public function testRetiredAndReservedManifestKeysNotRequired(): void
    {
        $tree = require base_path('lang/el/flinkiso.php');
        $flat = [];
        self::flatten($tree, 'flinkiso', $flat);
        // Retired LKP_DOC_STATUS values are not in the 422; retired keys are not required.
        $this->assertArrayNotHasKey('flinkiso.lookups.LKP_DOC_STATUS.draft', array_filter($flat, fn ($v) => $v !== ''));
    }

    private static function m13_4AddedKeys(): array
    {
        // M13.4 additive Greek keys not in frozen M11 manifest; M12 baseline remains 422.
        return [
            // M13.2 flagged addition approved by the v1.4.2 manifest (VR-028).
            'flinkiso.validation.calculated_value',
            'flinkiso.validation.currency',
            'flinkiso.validation.max_length_255',
            'flinkiso.validation.min_max',
            'flinkiso.validation.percentage',
            'flinkiso.validation.phone',
            'flinkiso.validation.url',
        ];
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

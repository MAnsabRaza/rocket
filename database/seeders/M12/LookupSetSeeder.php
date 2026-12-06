<?php

namespace Database\Seeders\M12;

use App\Models\FlinkISO\CatalogLookupSet;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use Illuminate\Support\Facades\DB;

/**
 * Mirrors the 19 frozen lookup sets into both the M12.1 lookup-set catalogue
 * and the runtime lookup/value tables consumed by ValidationEngine (VR-005).
 * Inactive retired sets stay present with is_active=false; values are never
 * deleted.
 */
class LookupSetSeeder extends M12Seeder
{
    /** @return array<int, array{key:string,name:string,values:array<int,string>}> */
    public static function sets(): array
    {
        $path = base_path('docs/M11_ISO_Catalog_Matrix_v1.4.1_Complete.txt');
        if (!is_file($path)) throw new \RuntimeException('The frozen M11 v1.4.1 matrix is missing.');
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $start = null;
        foreach ($lines as $index => $line) if (trim($line) === '[TABLE 9]') { $start = $index; break; }
        if ($start === null) throw new \RuntimeException('Lookup set table was not found in the frozen M11 matrix.');

        $sets = [];
        for ($i = $start + 1, $n = count($lines); $i < $n; $i++) {
            $line = trim($lines[$i]);
            if (str_starts_with($line, '[TABLE 10]')) break;
            if (!preg_match('/^(LKP_[A-Z0-9_]+)\s*\|(.*)$/', $line, $m)) continue;
            $columns = array_map('trim', explode('|', $line));
            $values = array_values(array_filter(
                array_map('trim', explode(',', $columns[2] ?? '')),
                fn ($value) => preg_match('/^[a-z][a-z0-9_]*$/', $value)
            ));
            if (!$values) throw new \RuntimeException("Lookup set {$m[1]} has no values.");
            $sets[] = ['key' => $m[1], 'name' => $columns[1] ?? $m[1], 'values' => $values];
        }

        if (count($sets) !== 19) throw new \RuntimeException('Expected 19 frozen lookup sets, found ' . count($sets) . '.');
        if (array_sum(array_map(fn ($set) => count($set['values']), $sets)) !== 83) {
            throw new \RuntimeException('Expected 83 frozen lookup values.');
        }
        return $sets;
    }

    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;
            $valueCreated = 0;
            $valueUpdated = 0;

            foreach (self::sets() as $set) {
                $key = $set['key'];
                $active = $key !== 'LKP_DOC_STATUS';

                $setRow = CatalogLookupSet::updateOrCreate(
                    ['set_key' => $key],
                    ['label_en' => $set['name'], 'label_key' => 'flinkiso.lookups.' . $key, 'version' => 1, 'is_active' => $active]
                );
                $setRow->wasRecentlyCreated ? $created++ : $updated++;

                $lookup = IsoCatalogLookup::updateOrCreate(
                    ['technical_key' => $key],
                    ['label_key' => ['en' => 'flinkiso.lookups.' . $key], 'version' => 1, 'is_active' => $active]
                );

                foreach ($set['values'] as $order => $value) {
                    $labelKey = 'flinkiso.lookups.' . $key . '.' . $value;
                    $row = IsoCatalogLookupValue::updateOrCreate(
                        ['lookup_id' => $lookup->id, 'value_key' => $value],
                        ['label_key' => ['en' => $labelKey], 'sort_order' => $order + 1, 'is_active' => $active]
                    );
                    $row->wasRecentlyCreated ? $valueCreated++ : $valueUpdated++;
                }
            }

            $this->expect('iso_catalog_lookup_sets', 19);
            $this->expect('iso_catalog_lookups', 19);
            $this->expect('iso_catalog_lookup_values', 83);
            $this->report('lookup_sets', $created, $updated);
            $this->report('lookup_values', $valueCreated, $valueUpdated);
        });
    }
}

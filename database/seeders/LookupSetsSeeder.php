<?php

namespace Database\Seeders;

use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Imports the approved M11 lookup table. Labels are stored as translation keys;
 * localized text remains in the translation catalogs and existing `el` entries
 * are intentionally never read-modified-written by this seeder.
 */
class LookupSetsSeeder extends Seeder
{
    public function run(): void
    {
        $path = base_path('docs/M11_ISO_Catalog_Matrix_v1.3.1_Complete.txt');
        if (!is_file($path)) throw new RuntimeException('Frozen M11 matrix source is missing.');
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        $start = array_search('3.1 Lookup sets', $lines, true);
        if ($start === false) throw new RuntimeException('Lookup set section was not found in the frozen M11 matrix.');

        DB::transaction(function () use ($lines, $start) {
            for ($i = $start + 1, $n = count($lines); $i < $n;) {
                $key = trim($lines[$i] ?? '');
                if (!preg_match('/^LKP_[A-Z0-9_]+$/', $key)) {
                    if (str_starts_with($key, '3.2 ')) break;
                    $i++; continue;
                }
                $name = trim($lines[$i + 1] ?? '');
                $valuesLine = trim($lines[$i + 2] ?? '');
                $values = array_values(array_filter(array_map('trim', explode(',', $valuesLine)), fn($v) => preg_match('/^[a-z][a-z0-9_]*$/', $v)));
                $lookup = IsoCatalogLookup::updateOrCreate(['technical_key' => $key], [
                    'label_key' => ['en' => 'flinkiso.lookups.' . strtolower($key), 'el' => 'flinkiso.lookups.' . strtolower($key), 'ar' => 'flinkiso.lookups.' . strtolower($key)],
                    'is_active' => $key !== 'LKP_DOC_STATUS',
                ]);
                foreach ($values as $order => $value) {
                    IsoCatalogLookupValue::updateOrCreate(['lookup_id' => $lookup->id, 'value_key' => $value], [
                        'label_key' => ['en' => 'flinkiso.lookup_values.' . strtolower($key) . '.' . $value,
                            'el' => 'flinkiso.lookup_values.' . strtolower($key) . '.' . $value,
                            'ar' => 'flinkiso.lookup_values.' . strtolower($key) . '.' . $value],
                        'sort_order' => $order + 1, 'is_active' => true,
                    ]);
                }
                $i += 5;
            }
        });
    }
}

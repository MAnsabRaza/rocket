<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogStandard;
use Illuminate\Support\Facades\DB;

/** Seeds the four frozen ISO standards. Reserved standards stay inactive. */
class StandardSeeder extends M12Seeder
{
    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;

            $rows = [
                ['code' => 'ISO9001', 'title' => 'ISO 9001', 'is_active' => true],
                ['code' => 'ISO14001', 'title' => 'ISO 14001', 'is_active' => true],
                ['code' => 'ISO45001', 'title' => 'ISO 45001', 'is_active' => false],
                ['code' => 'ISO27001', 'title' => 'ISO 27001', 'is_active' => false],
            ];

            foreach ($rows as $row) {
                $standard = IsoCatalogStandard::updateOrCreate(['code' => $row['code']], $row);
                $standard->wasRecentlyCreated ? $created++ : $updated++;
            }

            $this->expect('iso_catalog_standards', 4);
            $this->report('standards', $created, $updated);
        });
    }
}

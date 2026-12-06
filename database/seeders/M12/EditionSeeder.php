<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogStandard;
use Illuminate\Support\Facades\DB;

/**
 * Seeds editions. The schema has no primary/compatible column, so the 2026
 * edition is the primary mapping target and the 2015 edition is compatible via
 * the clause-equivalence table. ISO 45001 and ISO 27001 remain reserved.
 */
class EditionSeeder extends M12Seeder
{
    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;

            $rows = [
                ['ISO9001', 2026, '2026-09-16'],
                ['ISO9001', 2015, null],
                ['ISO14001', 2026, '2026-04-15'],
                ['ISO14001', 2015, null],
                ['ISO45001', 2018, null],
                ['ISO27001', 2022, null],
            ];

            foreach ($rows as [$code, $year, $publishedDate]) {
                $standardId = IsoCatalogStandard::where('code', $code)->value('id');
                if (!$standardId) throw new \RuntimeException("Standard {$code} must be seeded before its editions.");

                $edition = IsoCatalogEdition::updateOrCreate(
                    ['standard_id' => $standardId, 'version_year' => $year],
                    ['status' => 'active', 'published_date' => $publishedDate]
                );
                $edition->wasRecentlyCreated ? $created++ : $updated++;
            }

            $this->expect('iso_catalog_editions', 6);
            $this->report('editions', $created, $updated);
        });
    }
}

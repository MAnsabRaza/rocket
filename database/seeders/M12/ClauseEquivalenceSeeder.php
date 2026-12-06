<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogClause;
use Illuminate\Support\Facades\DB;

/** Seeds the frozen ISO 9001:2026 <-> 2015 clause equivalences. */
class ClauseEquivalenceSeeder extends M12Seeder
{
    /** @return array<int, string> */
    public static function sameClauses(): array
    {
        return [
            '4.1', '4.2', '4.3',
            '5.1.1', '5.1.2', '5.2', '5.3',
            '6.1.1', '6.1.2',
            '6.2', '6.3',
            '7.1.1', '7.1.2', '7.1.3', '7.1.4', '7.1.5',
            '7.2', '7.3', '7.4', '7.5',
            '8.1', '8.4', '8.5', '8.7',
            '9.1', '9.2', '9.3',
            '10.2',
        ];
    }

    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $sourceEdition = ClauseSeeder::editionId('ISO9001', 2026);
            $targetEdition = ClauseSeeder::editionId('ISO9001', 2015);
            $created = 0;
            $updated = 0;

            foreach (self::sameClauses() as $clause) {
                $sourceId = IsoCatalogClause::where('edition_id', $sourceEdition)->where('clause_number', $clause)->value('id');
                $targetId = IsoCatalogClause::where('edition_id', $targetEdition)->where('clause_number', $clause)->value('id');
                if (!$sourceId || !$targetId) {
                    throw new \RuntimeException("Clause equivalence {$clause} could not be resolved.");
                }
                $exists = DB::table('iso_catalog_clause_equivalences')
                    ->where('source_clause_id', $sourceId)->where('target_clause_id', $targetId)->exists();
                DB::table('iso_catalog_clause_equivalences')->updateOrInsert(
                    ['source_clause_id' => $sourceId, 'target_clause_id' => $targetId],
                    ['equivalence_type' => 'same', 'notes' => null, 'created_at' => now(), 'updated_at' => now()]
                );
                $exists ? $updated++ : $created++;
            }

            $sourceId = IsoCatalogClause::where('edition_id', $sourceEdition)->where('clause_number', '6.1.3')->value('id');
            $targetId = IsoCatalogClause::where('edition_id', $targetEdition)->where('clause_number', '6.1.2')->value('id');
            if (!$sourceId || !$targetId) {
                throw new \RuntimeException('The 6.1.3 -> 6.1.2 partial equivalence could not be resolved.');
            }
            $exists = DB::table('iso_catalog_clause_equivalences')
                ->where('source_clause_id', $sourceId)->where('target_clause_id', $targetId)->exists();
            DB::table('iso_catalog_clause_equivalences')->updateOrInsert(
                ['source_clause_id' => $sourceId, 'target_clause_id' => $targetId],
                [
                    'equivalence_type' => 'partial',
                    'notes' => 'ISO 9001:2015 clause 6.1.2 covers risks and opportunities together.',
                    'created_at' => now(), 'updated_at' => now(),
                ]
            );
            $exists ? $updated++ : $created++;

            $this->expect('iso_catalog_clause_equivalences', 29);
            $this->report('clause_equivalences', $created, $updated);
        });
    }
}

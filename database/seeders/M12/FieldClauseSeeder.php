<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogField;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Links each clause-bound field to its cited clauses on its own 2026 edition. */
class FieldClauseSeeder extends M12Seeder
{
    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $fields = IsoCatalogField::all()->keyBy('technical_key');
            $created = 0;
            $updated = 0;

            foreach (FieldSeeder::rows() as $row) {
                $field = $fields->get(trim((string) $row['technical_key']));
                if (!$field) throw new RuntimeException("Field {$row['technical_key']} is missing.");

                $standard = trim((string) $row['standard']);
                if (!preg_match('/^ISO\s+([0-9]+):([0-9]{4})$/', $standard, $m)) continue;
                $editionId = ClauseSeeder::editionId('ISO' . $m[1], (int) $m[2]);

                preg_match_all('/§\s*([0-9]+(?:\.[0-9]+)*)/', (string) $row['clause_mapping'], $matches);
                $clauseIds = [];
                foreach (array_unique($matches[1]) as $clauseNumber) {
                    $clause = IsoCatalogClause::where('edition_id', $editionId)->where('clause_number', $clauseNumber)->first();
                    if (!$clause) throw new RuntimeException("Clause {$clauseNumber} is missing for {$field->technical_key}.");
                    $clauseIds[] = $clause->id;
                }

                DB::table('iso_catalog_field_clauses')->where('field_id', $field->id)->delete();
                foreach (array_values(array_unique($clauseIds)) as $clauseId) {
                    DB::table('iso_catalog_field_clauses')->insert(['field_id' => $field->id, 'clause_id' => $clauseId]);
                    $created++;
                }
                $updated++;
            }

            $this->report('field_clauses', $created, $updated);
        });
    }
}

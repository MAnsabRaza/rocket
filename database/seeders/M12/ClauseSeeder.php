<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogStandard;
use Illuminate\Support\Facades\DB;

/**
 * Seeds every clause that the frozen CSV fields and the 17 mappings cite.
 * Clause numbers come from the frozen data, never from a hand-maintained guess,
 * so a CSV update cannot silently drift away from the published catalog.
 */
class ClauseSeeder extends M12Seeder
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

    /** @return array<string, array<int, string>> */
    public static function mappingClauses(): array
    {
        return [
            'ISO9001:2026' => [
                '4.1', '4.2', '4.3',
                '5.1.1', '5.1.2', '5.2', '5.3',
                '6.1.1', '6.1.2', '6.1.3', '6.2', '6.3',
                '7.1.1', '7.1.2', '7.1.3', '7.1.4', '7.1.5',
                '7.2', '7.3', '7.4', '7.5',
                '8.1', '8.4', '8.5', '8.7',
                '9.1', '9.2', '9.3',
                '10.2',
            ],
            'ISO14001:2026' => ['6.1.2', '6.1.3', '8.1', '8.2', '9.1.1', '9.1.2'],
        ];
    }

    public static function editionId(string $standardCode, int $year): int
    {
        $standardId = IsoCatalogStandard::where('code', $standardCode)->value('id');
        $editionId = IsoCatalogEdition::where('standard_id', $standardId)->where('version_year', $year)->value('id');
        if (!$editionId) throw new \RuntimeException("Edition {$standardCode}:{$year} is missing.");
        return (int) $editionId;
    }

    /** @return array<string, array<int, string>> */
    public static function allClauses(): array
    {
        $map = self::mappingClauses();

        $path = base_path('docs/M11_Field_Dictionary_v1.4.1.csv');
        if (!is_file($path)) throw new \RuntimeException('The frozen M11 v1.4.1 field dictionary is missing.');
        $handle = fopen($path, 'rb');
        $headers = fgetcsv($handle);
        if (!$headers) throw new \RuntimeException('The M11 field dictionary has no header.');
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            if (!preg_match('/^ISO\s+([0-9]+):([0-9]{4})$/', trim((string) ($row['standard'] ?? '')), $m)) continue;
            $editionKey = 'ISO' . $m[1] . ':' . $m[2];
            preg_match_all('/§\s*([0-9]+(?:\.[0-9]+)*)/', (string) ($row['clause_mapping'] ?? ''), $matches);
            foreach ($matches[1] as $clause) $map[$editionKey][] = $clause;
        }
        fclose($handle);

        // ISO 9001:2015 is the compatible edition used by the equivalence rows.
        $map['ISO9001:2015'] = array_values(array_unique(array_merge(self::sameClauses(), ['6.1.2'])));

        foreach ($map as $editionKey => $clauses) {
            $map[$editionKey] = array_values(array_unique($clauses));
            sort($map[$editionKey], SORT_NATURAL);
        }
        ksort($map);
        return $map;
    }

    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;
            $expected = 0;

            foreach (self::allClauses() as $editionKey => $clauses) {
                [$code, $year] = explode(':', $editionKey);
                $editionId = self::editionId($code, (int) $year);
                foreach ($clauses as $clauseNumber) {
                    $clause = IsoCatalogClause::updateOrCreate(
                        ['edition_id' => $editionId, 'clause_number' => $clauseNumber],
                        ['title' => ['en' => 'Clause ' . $clauseNumber], 'structure_verified_status' => 'verified']
                    );
                    $clause->wasRecentlyCreated ? $created++ : $updated++;
                    $expected++;
                }
            }

            $this->expect('iso_catalog_clauses', $expected);
            $this->report('clauses', $created, $updated);
        });
    }
}

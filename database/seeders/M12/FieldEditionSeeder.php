<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogStandard;
use Illuminate\Support\Facades\DB;

/** Links fields to the editions they apply to; common fields apply everywhere. */
class FieldEditionSeeder extends M12Seeder
{
    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $fields = IsoCatalogField::all();
            $created = 0;

            $allEditions = IsoCatalogEdition::all();
            foreach ($fields as $field) {
                $ids = collect();
                if (($field->module_key ?? null) === 'ALL') {
                    // Common fields are reusable across every active 2026 standard.
                    $ids = $allEditions->where('status', 'active')->where('version_year', 2026)->pluck('id');
                } elseif ($field->standard_code) {
                    $standard = IsoCatalogStandard::where('code', $field->standard_code)->value('id');
                    if ($standard) {
                        $edition = IsoCatalogEdition::where('standard_id', $standard)->where('version_year', 2026)->value('id');
                        if ($edition) $ids->push($edition);
                        // edition applicability for ISO 9001 can also point at 2015.
                        if (str_contains((string) $field->edition_applicability, '2015')) {
                            $old = IsoCatalogEdition::where('standard_id', $standard)->where('version_year', 2015)->value('id');
                            if ($old) $ids->push($old);
                        }
                    }
                }

                DB::table('iso_catalog_field_editions')->where('field_id', $field->id)->delete();
                foreach ($ids->unique()->values() as $editionId) {
                    DB::table('iso_catalog_field_editions')->insert(['field_id' => $field->id, 'edition_id' => $editionId]);
                    $created++;
                }
            }

            $this->report('field_editions', $created, 0);
        });
    }
}

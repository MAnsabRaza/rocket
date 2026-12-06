<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogModule;
use Illuminate\Support\Facades\DB;

/** Seeds the 17 frozen catalog modules. */
class ModuleSeeder extends M12Seeder
{
    /** @return array<int, string> */
    public static function moduleKeys(): array
    {
        return [
            'context_organization', 'leadership', 'planning', 'resources',
            'monitoring_resources', 'competence', 'documented_information',
            'operational_planning', 'external_providers', 'service_provision',
            'nonconforming_output', 'performance_evaluation', 'internal_audit',
            'management_review', 'corrective_action', 'environmental_aspects',
            'compliance_evaluation',
        ];
    }

    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;

            foreach (self::moduleKeys() as $key) {
                $label = self::humanize($key);
                $module = IsoCatalogModule::updateOrCreate(
                    ['technical_key' => $key],
                    ['name' => ['en' => $label], 'description' => ['en' => $label], 'is_active' => true]
                );
                $module->wasRecentlyCreated ? $created++ : $updated++;
            }

            $this->expect('iso_catalog_modules', 17);
            $this->report('modules', $created, $updated);
        });
    }
}

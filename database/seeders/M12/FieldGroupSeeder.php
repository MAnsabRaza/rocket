<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogModule;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the 17 module field groups plus the shared "common" group used by the
 * 15 common fields. The frozen table lists 17 module groups; the common group is
 * the schema-level home for the shared field block.
 */
class FieldGroupSeeder extends M12Seeder
{
    /** @return array<string, string|null> group key => module key */
    public static function groups(): array
    {
        return [
            'context_analysis' => 'context_organization',
            'leadership_commitment' => 'leadership',
            'risk_opportunity_planning' => 'planning',
            'resource_management' => 'resources',
            'calibration_control' => 'monitoring_resources',
            'competence_training' => 'competence',
            'document_control' => 'documented_information',
            'operational_planning' => 'operational_planning',
            'supplier_control' => 'external_providers',
            'service_delivery' => 'service_provision',
            'nonconforming_output' => 'nonconforming_output',
            'monitoring_measurement' => 'performance_evaluation',
            'audit_program' => 'internal_audit',
            'management_review' => 'management_review',
            'corrective_action' => 'corrective_action',
            'environmental_aspects' => 'environmental_aspects',
            'compliance_evaluation' => 'compliance_evaluation',
            'common' => null,
        ];
    }

    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;
            $order = 0;

            foreach (self::groups() as $key => $moduleKey) {
                $moduleId = $moduleKey
                    ? IsoCatalogModule::where('technical_key', $moduleKey)->value('id')
                    : null;
                if ($moduleKey && !$moduleId) {
                    throw new \RuntimeException("Module {$moduleKey} must be seeded before field groups.");
                }

                $group = IsoCatalogFieldGroup::updateOrCreate(
                    ['technical_key' => $key],
                    ['module_id' => $moduleId, 'name' => ['en' => self::humanize($key)], 'display_order' => ++$order]
                );
                $group->wasRecentlyCreated ? $created++ : $updated++;
            }

            $this->expect('iso_catalog_field_groups', 18);
            $this->report('field_groups', $created, $updated);
        });
    }
}

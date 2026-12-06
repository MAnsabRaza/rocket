<?php

namespace Database\Seeders\M12;

use App\Models\FlinkISO\CatalogMapping;
use App\Models\FlinkISO\CatalogMappingClause;
use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Seeds the 17 frozen clause-to-module mappings (M11 §1.3 TABLE 5). */
class MappingSeeder extends M12Seeder
{
    /** @return array<int, array{id:string,standard:string,clauses:string,module:string,group:string}> */
    public static function mappings(): array
    {
        return [
            ['id' => 'QMS-2026-4-CONTEXT', 'standard' => 'ISO9001', 'clauses' => '4.1;4.2;4.3', 'module' => 'context_organization', 'group' => 'context_analysis'],
            ['id' => 'QMS-2026-5-LEADERSHIP', 'standard' => 'ISO9001', 'clauses' => '5.1.1;5.1.2;5.2;5.3', 'module' => 'leadership', 'group' => 'leadership_commitment'],
            ['id' => 'QMS-2026-6-PLANNING', 'standard' => 'ISO9001', 'clauses' => '6.1.1;6.1.2;6.1.3;6.2;6.3', 'module' => 'planning', 'group' => 'risk_opportunity_planning'],
            ['id' => 'QMS-2026-7.1-RESOURCES', 'standard' => 'ISO9001', 'clauses' => '7.1.1;7.1.2;7.1.3;7.1.4', 'module' => 'resources', 'group' => 'resource_management'],
            ['id' => 'QMS-2026-7.1.5-MEASUREMENT', 'standard' => 'ISO9001', 'clauses' => '7.1.5', 'module' => 'monitoring_resources', 'group' => 'calibration_control'],
            ['id' => 'QMS-2026-7.2-COMPETENCE', 'standard' => 'ISO9001', 'clauses' => '7.2;7.3;7.4', 'module' => 'competence', 'group' => 'competence_training'],
            ['id' => 'QMS-2026-7.5-DOCCTRL', 'standard' => 'ISO9001', 'clauses' => '7.5', 'module' => 'documented_information', 'group' => 'document_control'],
            ['id' => 'QMS-2026-8.1-OPSPLAN', 'standard' => 'ISO9001', 'clauses' => '8.1', 'module' => 'operational_planning', 'group' => 'operational_planning'],
            ['id' => 'QMS-2026-8.4-EXTERNAL', 'standard' => 'ISO9001', 'clauses' => '8.4', 'module' => 'external_providers', 'group' => 'supplier_control'],
            ['id' => 'QMS-2026-8.5-PROVISION', 'standard' => 'ISO9001', 'clauses' => '8.5', 'module' => 'service_provision', 'group' => 'service_delivery'],
            ['id' => 'QMS-2026-8.7-NONCONFORMING', 'standard' => 'ISO9001', 'clauses' => '8.7', 'module' => 'nonconforming_output', 'group' => 'nonconforming_output'],
            ['id' => 'QMS-2026-9.1-PERFORMANCE', 'standard' => 'ISO9001', 'clauses' => '9.1', 'module' => 'performance_evaluation', 'group' => 'monitoring_measurement'],
            ['id' => 'QMS-2026-9.2-INTERNAL-AUDIT', 'standard' => 'ISO9001', 'clauses' => '9.2', 'module' => 'internal_audit', 'group' => 'audit_program'],
            ['id' => 'QMS-2026-9.3-MGMT-REVIEW', 'standard' => 'ISO9001', 'clauses' => '9.3', 'module' => 'management_review', 'group' => 'management_review'],
            ['id' => 'QMS-2026-10.2-CORRECTIVE', 'standard' => 'ISO9001', 'clauses' => '10.2', 'module' => 'corrective_action', 'group' => 'corrective_action'],
            ['id' => 'EMS-2026-6.1-ASPECTS', 'standard' => 'ISO14001', 'clauses' => '6.1.2;6.1.3(primary);8.1(referenced);8.2(referenced);9.1.1(referenced)', 'module' => 'environmental_aspects', 'group' => 'environmental_aspects'],
            ['id' => 'EMS-2026-9.1.2-COMPLIANCE', 'standard' => 'ISO14001', 'clauses' => '9.1.2', 'module' => 'compliance_evaluation', 'group' => 'compliance_evaluation'],
        ];
    }

    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;
            $clauseCreated = 0;
            $clauseUpdated = 0;

            foreach (self::mappings() as $mapping) {
                $standard = IsoCatalogStandard::where('code', $mapping['standard'])->first();
                if (!$standard) throw new RuntimeException("Standard {$mapping['standard']} is missing.");
                $edition = IsoCatalogEdition::where('standard_id', $standard->id)->where('version_year', 2026)->first();
                $module = IsoCatalogModule::where('technical_key', $mapping['module'])->first();
                $group = IsoCatalogFieldGroup::where('technical_key', $mapping['group'])->first();
                if (!$edition || !$module || !$group) throw new RuntimeException("Mapping dependencies for {$mapping['id']} are incomplete.");

                $row = CatalogMapping::updateOrCreate(
                    ['mapping_key' => $mapping['id']],
                    ['standard_id' => $standard->id, 'edition_id' => $edition->id, 'module_id' => $module->id, 'field_group_id' => $group->id]
                );
                $row->wasRecentlyCreated ? $created++ : $updated++;

                // Remove stale clauses so re-seeding never accumulates duplicates.
                DB::table('iso_catalog_mapping_clauses')->where('mapping_id', $row->id)->delete();
                foreach ($this->expandClauses($mapping['clauses']) as $clauseNumber => $relationship) {
                    $clause = IsoCatalogClause::where('edition_id', $edition->id)->where('clause_number', $clauseNumber)->first();
                    if (!$clause) throw new RuntimeException("Clause {$clauseNumber} is missing for mapping {$mapping['id']}.");
                    DB::table('iso_catalog_mapping_clauses')->insert([
                        'mapping_id' => $row->id, 'clause_id' => $clause->id, 'relationship' => $relationship,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $clauseCreated++;
                }
            }

            $this->expect('iso_catalog_mappings', 17);
            $this->report('mappings', $created, $updated);
            $this->report('mapping_clauses', $clauseCreated, $clauseUpdated);
        });
    }

    /** @return array<string, string> clause => relationship */
    private function expandClauses(string $list): array
    {
        $result = [];
        foreach (explode(';', $list) as $part) {
            $part = trim($part);
            $relationship = 'primary';
            if (str_contains($part, '(referenced)')) { $relationship = 'referenced'; $part = trim(str_replace('(referenced)', '', $part)); }
            elseif (str_contains($part, '(primary)')) { $part = trim(str_replace('(primary)', '', $part)); }
            if (preg_match('/^(\d+(?:\.\d+)*)-(\d+(?:\.\d+)*)$/', $part, $m)) {
                $start = explode('.', $m[1]);
                $end = (int) $m[2];
                $prefix = implode('.', array_slice($start, 0, -1));
                $first = (int) end($start);
                for ($i = $first; $i <= $end; $i++) $result[($prefix !== '' ? $prefix . '.' : '') . $i] = $relationship;
            } elseif ($part !== '') $result[$part] = $relationship;
        }
        return $result;
    }
}

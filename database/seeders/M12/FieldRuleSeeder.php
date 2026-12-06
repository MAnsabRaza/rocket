<?php

namespace Database\Seeders\M12;

use App\Models\FlinkISO\CatalogFieldRule;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogValidationRule;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Attaches field validation rules to both M12.1 rule tables. */
class FieldRuleSeeder extends M12Seeder
{
    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;
            $pivotCreated = 0;
            $pivotUpdated = 0;

            $fields = IsoCatalogField::all()->keyBy('technical_key');
            $rules = IsoCatalogValidationRule::all()->keyBy('rule_id');
            if ($fields->isEmpty()) throw new RuntimeException('Fields must be seeded before field rules.');
            if ($rules->count() !== 28) throw new RuntimeException('Validation rules must be seeded before field rules.');

            foreach (FieldSeeder::rows() as $row) {
                $field = $fields->get(trim((string) $row['technical_key']));
                if (!$field) throw new RuntimeException("Field {$row['technical_key']} is missing.");

                $parameters = null;
                if (trim((string) $row['validation_parameters']) !== '') {
                    $parameters = json_decode((string) $row['validation_parameters'], true);
                    if (!is_array($parameters)) throw new RuntimeException("Invalid validation_parameters JSON for {$field->technical_key}.");
                }

                $ruleIds = [];
                foreach (array_filter(explode(';', (string) $row['validation_rules'])) as $ruleId) {
                    $ruleId = trim($ruleId);
                    if (!preg_match('/^VR-[0-9]{3}$/', $ruleId)) continue;
                    $ruleIds[] = $ruleId;
                }

                $sort = 0;
                foreach (array_values(array_unique($ruleIds)) as $ruleId) {
                    $rule = $rules->get($ruleId);
                    if (!$rule) throw new RuntimeException("Validation rule {$ruleId} is not in the frozen catalogue.");
                    $ruleParameters = is_array($parameters) && array_key_exists($ruleId, $parameters) ? $parameters[$ruleId] : null;
                    $sort++;

                    $model = CatalogFieldRule::updateOrCreate(
                        ['field_id' => $field->id, 'rule_id' => $rule->id],
                        ['parameters' => $ruleParameters, 'sort_order' => $sort]
                    );
                    $model->wasRecentlyCreated ? $created++ : $updated++;

                    $exists = DB::table('iso_catalog_field_validation_rules')
                        ->where('field_id', $field->id)->where('validation_rule_id', $rule->id)->exists();
                    DB::table('iso_catalog_field_validation_rules')->updateOrInsert(
                        ['field_id' => $field->id, 'validation_rule_id' => $rule->id],
                        ['parameters' => $ruleParameters ? json_encode($ruleParameters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]
                    );
                    $exists ? $pivotUpdated++ : $pivotCreated++;
                }
            }

            $this->report('field_rules', $created, $updated);
            $this->report('field_validation_pivot', $pivotCreated, $pivotUpdated);
        });
    }
}

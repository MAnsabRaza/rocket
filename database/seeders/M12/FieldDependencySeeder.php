<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogField;
use App\Models\FlinkISO\CatalogDependency;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Seeds 14 conditional requirements (M11 §4.3 / VR-013) plus 7 VR-021
 * date-order pairs. Conditional requirements use the nullable-target
 * iso_catalog_dependencies table; date pairs use iso_catalog_field_dependencies.
 */
class FieldDependencySeeder extends M12Seeder
{
    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $path = base_path('docs/iso-catalog/validation-rules.v1.3.0.yaml');
            if (!is_file($path)) throw new RuntimeException('The frozen M11 v1.3.0 validation-rule source is missing.');
            $document = Yaml::parseFile($path);
            $conditional = $document['conditional_fields'] ?? [];
            $datePairs = $document['date_pairs'] ?? [];

            if (count($conditional) !== 14) throw new RuntimeException('Expected 14 conditional fields, found ' . count($conditional) . '.');
            if (count($datePairs) !== 7) throw new RuntimeException('Expected 7 date-order pairs, found ' . count($datePairs) . '.');

            $fields = IsoCatalogField::all()->keyBy('technical_key');
            $created = 0;
            $updated = 0;
            $pairCreated = 0;
            $pairUpdated = 0;

            foreach ($conditional as $fieldKey => $expression) {
                $field = $fields->get($fieldKey);
                if (!$field) throw new RuntimeException("Conditional field {$fieldKey} is missing.");
                $targetKey = $this->targetField((string) $expression);
                $targetId = $targetKey && $fields->has($targetKey) ? $fields->get($targetKey)->id : null;

                $dependency = CatalogDependency::updateOrCreate(
                    ['dependency_key' => 'cond.' . $fieldKey],
                    [
                        'source_field_id' => $field->id,
                        'target_field_id' => $targetId,
                        'condition_expression' => $expression,
                        'action' => 'require',
                        'parameters' => null,
                        'status' => 'active',
                    ]
                );
                $dependency->wasRecentlyCreated ? $created++ : $updated++;
            }

            foreach ($datePairs as $fieldKey => $config) {
                $field = $fields->get($fieldKey);
                $reference = (string) ($config['on_or_after'] ?? '');
                $referenceField = $fields->get($reference);
                if (!$field || !$referenceField) throw new RuntimeException("Date-order pair {$fieldKey}/{$reference} could not be resolved.");
                $allowEqual = (bool) ($config['allow_equal'] ?? true);

                $exists = DB::table('iso_catalog_field_dependencies')
                    ->where('field_id', $field->id)->where('depends_on_field_id', $referenceField->id)->where('dependency_type', 'date_order')->exists();
                DB::table('iso_catalog_field_dependencies')->updateOrInsert(
                    ['field_id' => $field->id, 'depends_on_field_id' => $referenceField->id, 'dependency_type' => 'date_order'],
                    [
                        'expression' => 'date_order(' . $reference . ')',
                        'parameters' => json_encode(['reference_field' => $reference, 'allow_equal' => $allowEqual, 'when_set' => (bool) ($config['when_set'] ?? false)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'created_at' => now(), 'updated_at' => now(),
                    ]
                );
                $exists ? $pairUpdated++ : $pairCreated++;
            }

            $this->expect('iso_catalog_dependencies', 14);
            $this->report('conditional_dependencies', $created, $updated);
            $this->report('date_order_pairs', $pairCreated, $pairUpdated);
        });
    }

    private function targetField(string $expression): ?string
    {
        if (preg_match('/^required_unless_set\(([a-z0-9_]+)\)$/', $expression, $m)) return $m[1];
        if (preg_match('/^set_together\(([a-z0-9_]+)\)$/', $expression, $m)) return $m[1];
        if (preg_match('/^([a-z][a-z0-9_]*)_in\(.*\)$/', $expression, $m)) return $m[1];
        return null;
    }
}

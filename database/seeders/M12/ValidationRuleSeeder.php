<?php

namespace Database\Seeders\M12;

use App\Models\IsoCatalogValidationRule;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/** Seeds the 28 rule definitions from validation-rules.v1.3.0.yaml. */
class ValidationRuleSeeder extends M12Seeder
{
    public function run(): void
    {
        $this->enter();

        $path = base_path('docs/iso-catalog/validation-rules.v1.3.0.yaml');
        if (!is_file($path)) throw new RuntimeException('The frozen M11 v1.3.0 validation-rule source is missing.');
        $document = Yaml::parseFile($path);
        $rules = $document['rules'] ?? [];
        if (count($rules) !== 28) throw new RuntimeException('Expected 28 validation rules, found ' . count($rules) . '.');

        DB::transaction(function () use ($rules): void {
            $created = 0;
            $updated = 0;

            foreach ($rules as $rule) {
                if (empty($rule['rule_id'])) throw new RuntimeException('A validation rule has no rule_id.');
                $type = (string) ($rule['type'] ?? 'unspecified');
                $status = $rule['status'] ?? ($type === 'retired' ? 'retired' : 'active');
                $description = $rule['description'] ?? $rule['scope'] ?? $rule['precedence'] ?? null;
                if ($description === null) $description = $type;

                $model = IsoCatalogValidationRule::updateOrCreate(
                    ['rule_id' => $rule['rule_id']],
                    [
                        'rule_type' => $type,
                        'description' => $description,
                        'default_message_key' => $rule['message_key'] ?? null,
                        'parameters' => $rule['parameters'] ?? null,
                        'status' => $status,
                    ]
                );
                $model->wasRecentlyCreated ? $created++ : $updated++;
            }

            $this->expect('iso_catalog_validation_rules', 28);
            $this->expect('iso_catalog_validation_rules', 1, ['rule_id' => 'VR-028']);
            $this->report('validation_rules', $created, $updated);
        });
    }
}

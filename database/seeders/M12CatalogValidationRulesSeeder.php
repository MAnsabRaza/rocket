<?php

namespace Database\Seeders;

use App\Models\IsoCatalogValidationRule;
use Illuminate\Database\Seeder;
use Symfony\Component\Yaml\Yaml;
use RuntimeException;

class M12CatalogValidationRulesSeeder extends Seeder
{
    public function run(): void
    {
        $path = base_path('docs/iso-catalog/validation-rules.v1.1.0.yaml');
        if (!is_file($path)) throw new RuntimeException('Frozen M11 validation rule source is missing.');
        $document = Yaml::parseFile($path);
        foreach ($document['rules'] ?? [] as $rule) {
            if (empty($rule['rule_id'])) continue;
            IsoCatalogValidationRule::updateOrCreate(['rule_id' => $rule['rule_id']], [
                'rule_type' => $rule['type'] ?? 'unspecified',
                'description' => $rule['description'] ?? ($rule['scope'] ?? null),
                'default_message_key' => $rule['message_key'] ?? null,
                'parameters' => $rule['parameters'] ?? null,
                'status' => $rule['status'] ?? (($rule['type'] ?? '') === 'retired' ? 'retired' : 'active'),
            ]);
        }
    }
}

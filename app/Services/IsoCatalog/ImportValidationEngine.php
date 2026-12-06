<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoCatalogField;
use Closure;

/**
 * M12.5 import-boundary validation engine.
 *
 * The frozen catalog stores the placeholder `organisation_timezone` for
 * VR-015. PHP cannot use it as a timezone, so this additive subclass resolves
 * it to the application timezone before delegating to the M12.3 engine.
 */
class ImportValidationEngine extends ValidationEngine
{
    public function __construct(?Closure $uniqueValueExists = null)
    {
        parent::__construct($uniqueValueExists);
    }

    public function validate(array $data, iterable $fields, ?string $moduleKey = null, ?int $recordId = null): array
    {
        $normalized = [];
        foreach ($fields as $field) {
            if ($field instanceof IsoCatalogField) $this->normalizeField($field);
            $normalized[] = $field;
        }
        return parent::validate($data, $normalized, $moduleKey, $recordId);
    }

    private function normalizeField(IsoCatalogField $field): void
    {
        $params = (array) ($field->validation_parameters ?? []);
        if (($params['VR-015']['timezone'] ?? null) === 'organisation_timezone') {
            $params['VR-015']['timezone'] = (string) config('app.timezone');
            $field->validation_parameters = $params;
        }
        foreach ($field->validationRules as $rule) {
            if ($rule->rule_id !== 'VR-015') continue;
            $pivot = $rule->pivot?->parameters;
            $decoded = is_string($pivot) ? (json_decode($pivot, true) ?: []) : (array) $pivot;
            if (($decoded['timezone'] ?? null) === 'organisation_timezone') {
                $decoded['timezone'] = (string) config('app.timezone');
                if ($rule->pivot) $rule->pivot->parameters = json_encode($decoded);
            }
        }
    }
}

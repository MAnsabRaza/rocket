<?php

namespace App\Services\FlinkISO\DynamicForm;

use App\Models\IsoCatalogField;
use App\Services\IsoCatalog\ValidationEngine;
use Illuminate\Support\Facades\DB;

/**
 * Maps catalog VR-001..VR-028 to Laravel + Alpine-equivalent rules.
 * Full 28-rule enforcement remains in `ValidationEngine`; this mapper exposes
 * the declarative base rules for FormRequest/client parity.
 */
class ValidationMapper
{
    public function __construct(private readonly ValidationEngine $engine) {}

    /** @return array<string, array<int, string>> */
    public function rulesFor(IsoCatalogField $field, array $data = [], ?string $moduleKey = null, string $prefix = ''): array
    {
        $key = $prefix . $field->technical_key;
        $required = !$field->isProtected() && $this->isRequired($field, $data, $moduleKey);
        $rules = [$required ? 'required' : 'nullable'];
        $rules = array_merge($rules, $this->typeRules($field));

        $maxLength = $this->maxLength($field);
        if ($maxLength !== null) $rules[] = 'max:' . $maxLength;

        foreach ($field->validationRules as $rule) {
            if ($rule->status !== 'active') continue;
            $p = array_merge($this->decode($rule->pivot?->parameters ?? []), (array)(((array)($field->validation_parameters ?? []))[$rule->rule_id] ?? []));
            switch ($rule->rule_id) {
                case 'VR-002': $rules[] = 'max:' . max(1, (int)($p['max'] ?? $maxLength ?? 5000)); break;
                case 'VR-003': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['min'] ?? -999999999) . ',' . ($p['max'] ?? 999999999); break;
                case 'VR-004': $rules[] = 'date_format:' . ($p['format'] ?? 'Y-m-d'); break;
                case 'VR-005': $lookup = $p['lookup_set'] ?? $field->lookup_key; if ($lookup) $rules[] = 'in:' . implode(',', $this->lookupValues((string)$lookup)); break;
                case 'VR-006': $rules[] = 'integer'; if (isset($p['min'])) $rules[] = 'min:' . $p['min']; if (isset($p['max'])) $rules[] = 'max:' . $p['max']; break;
                case 'VR-007': $rules[] = 'numeric'; break;
                case 'VR-008': $rules[] = 'email'; break;
                case 'VR-009': $rules[] = 'regex:/' . str_replace('/', '\\/', (string)($p['pattern'] ?? '^[A-Za-z0-9._-]+$')) . '/D'; if (isset($p['max'])) $rules[] = 'max:' . (int)$p['max']; break;
                case 'VR-011': if (isset($p['min'])) $rules[] = 'min:' . $p['min']; if (isset($p['max'])) $rules[] = 'max:' . $p['max']; break;
                case 'VR-013': if (!empty($p['condition']) && $this->engine->evaluateExpression((string)$p['condition'], $data, $moduleKey)) $rules[] = 'required'; break;
                case 'VR-015': $rules[] = 'before_or_equal:today'; break;
                case 'VR-016': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['scale_min'] ?? 0) . ',' . ($p['scale_max'] ?? 100); break;
                case 'VR-017': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['min'] ?? 0) . ',' . ($p['max'] ?? 100); break;
                case 'VR-018': $rules[] = 'date_format:' . ($p['format'] ?? 'Y-m-d'); break;
                case 'VR-019': $rules[] = 'numeric'; if (isset($p['min'])) $rules[] = 'min:' . $p['min']; break;
                case 'VR-021': if (!empty($p['reference_field'])) $rules[] = 'after_or_equal:' . $p['reference_field']; break;
                case 'VR-023': $rules[] = 'json'; break;
                case 'VR-024': $rules[] = 'regex:/^[0-9+(). -]{5,32}$/'; break;
                case 'VR-025': $rules[] = 'url'; break;
                case 'VR-027': $rules[] = 'different:' . ($p['reference_field'] ?? 'common_created_by'); break;
                // VR-001 requiredness handled above; VR-005..VR-028 full checks in ValidationEngine; VR-010/VR-020/VR-022/VR-026/VR-028 not safe string-only rules.
            }
        }

        return [$key => array_values(array_unique($rules))];
    }

    public function isRequired(IsoCatalogField $field, array $data, ?string $moduleKey = null): bool
    {
        if ($field->required_rule === 'always') return true;
        if ($field->required_rule !== 'conditional') return false;
        $condition = (string)($field->required_condition ?? '');
        return $condition !== '' && $this->engine->evaluateExpression($condition, $data, $moduleKey);
    }

    /** @return array<int, string> */
    public function matrix(): array
    {
        return [
            'VR-001' => 'required',
            'VR-002' => 'max:N / max-length counter',
            'VR-003' => 'numeric + between',
            'VR-004' => 'date_format / date + format',
            'VR-005' => 'in:activeLookupValues',
            'VR-006' => 'integer + min/max',
            'VR-007' => 'numeric + decimal-precision check',
            'VR-008' => 'email',
            'VR-009' => 'regex + max',
            'VR-010' => 'file + MIME/size/count; server re-checks detected MIME',
            'VR-011' => 'min/max; reserved',
            'VR-012' => 'safe condition; visibility/enable only; VR-013 wins',
            'VR-013' => 'safe required_condition evaluator; required/visibility',
            'VR-014' => 'retired; no rule',
            'VR-015' => 'before_or_equal:today',
            'VR-016' => 'numeric + between scale',
            'VR-017' => 'numeric + between 0,100; reserved',
            'VR-018' => 'date_format:Y-m-d; boundary',
            'VR-019' => 'numeric + min; reserved',
            'VR-020' => 'role-scoped user check',
            'VR-021' => 'after_or_equal reference; safe date compare',
            'VR-022' => 'unique in scope; callback',
            'VR-023' => 'json + schema; client + server',
            'VR-024' => 'phone regex; reserved',
            'VR-025' => 'url; reserved',
            'VR-026' => 'referenced user/department/process exists + active',
            'VR-027' => 'different + override permission + reason + audit',
            'VR-028' => 'calculated_value; server recalculates; reject mismatch; read-only preview',
        ];
    }

    /** @return array<int, string> */
    private function lookupValues(string $lookup): array
    {
        return DB::table('iso_catalog_lookup_values')
            ->join('iso_catalog_lookups', 'iso_catalog_lookups.id', '=', 'iso_catalog_lookup_values.lookup_id')
            ->where('iso_catalog_lookups.technical_key', $lookup)
            ->where('iso_catalog_lookups.is_active', true)
            ->where('iso_catalog_lookup_values.is_active', true)
            ->orderBy('iso_catalog_lookup_values.sort_order')->pluck('iso_catalog_lookup_values.value_key')->all();
    }

    /** @return array<int, string> */
    private function typeRules(IsoCatalogField $field): array
    {
        $type = (string)$field->data_type;
        if ($type === 'boolean') return ['boolean'];
        if ($type === 'integer') return ['integer'];
        if ($type === 'decimal') return ['numeric'];
        if ($type === 'date') return ['date'];
        if ($type === 'datetime') return ['date'];
        if ($type === 'json') return ['nullable']; // JSON string or array; VR-023 validates schema
        if (str_starts_with($type, 'relation:')) return ['integer']; // target existence in ValidationEngine VR-026
        if ($type === 'attachment') return []; // VR-010 handles UploadedFile
        return [];
    }

    private function maxLength(IsoCatalogField $field): ?int
    {
        if (preg_match('/^string:(\d+)$/', (string)$field->data_type, $m)) return (int)$m[1];
        return null;
    }

    private function decode($value): array
    {
        if (is_array($value)) return $value;
        if (!is_string($value) || $value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }
}

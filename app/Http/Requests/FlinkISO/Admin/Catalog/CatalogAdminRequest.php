<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

abstract class CatalogAdminRequest extends FormRequest
{
    protected string $entity;
    protected bool $updating = false;

    public function authorize(): bool
    {
        return Gate::allows('admin_iso_catalog_manage');
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'description', 'title', 'label_key', 'validation_parameters', 'locale_coverage', 'parameters', 'clause_ids', 'edition_ids', 'validation_rule_ids'] as $key) {
            $value = $this->input($key);
            if (is_string($value) && in_array($key, ['name', 'description', 'title', 'label_key', 'validation_parameters', 'locale_coverage', 'parameters'], true)) {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) $this->merge([$key => $decoded]);
            }
        }
    }

    public function rules(): array
    {
        $keyRules = $this->keyRules();
        if ($this->updating && $keyRules) $keyRules[array_key_first($keyRules)] = ['prohibited'];
        $common = ['is_active' => ['sometimes', 'boolean'], 'status' => ['sometimes', 'string', 'max:24']];
        return match ($this->entity) {
            'standards' => $keyRules + ['title' => ['required', 'string', 'max:190'], 'is_active' => ['sometimes', 'boolean']],
            'editions' => ['standard_id' => $this->updating ? ['prohibited'] : ['required', 'integer', 'exists:iso_catalog_standards,id'], 'version_year' => $this->updating ? ['prohibited'] : ['required', 'integer', 'between:1900,2200', Rule::unique('iso_catalog_editions', 'version_year')->where(fn($q) => $q->where('standard_id', $this->input('standard_id')))], 'published_date' => ['nullable', 'date'], 'status' => ['sometimes', Rule::in(['active', 'inactive', 'proposed', 'retired'])]],
            'clauses' => ['edition_id' => $this->updating ? ['prohibited'] : ['required', 'integer', 'exists:iso_catalog_editions,id'], 'clause_number' => $this->updating ? ['prohibited'] : ['required', 'string', 'max:32', Rule::unique('iso_catalog_clauses', 'clause_number')->where(fn($q) => $q->where('edition_id', $this->input('edition_id')))], 'title' => ['nullable', 'array'], 'title.*' => ['nullable', 'string', 'max:190'], 'structure_verified_status' => ['required', Rule::in(['unverified', 'verified', 'not_applicable'])]],
            'modules' => $keyRules + ['name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:190'], 'name.*' => ['nullable', 'string', 'max:190'], 'description' => ['nullable', 'array'], 'description.*' => ['nullable', 'string', 'max:1000'], 'is_active' => ['sometimes', 'boolean']],
            'field-groups' => $keyRules + ['module_id' => ['nullable', 'integer', 'exists:iso_catalog_modules,id'], 'name' => ['required', 'array'], 'name.en' => ['required', 'string', 'max:190'], 'name.*' => ['nullable', 'string', 'max:190'], 'display_order' => ['sometimes', 'integer', 'min:0']],
            'fields' => $keyRules + ['label_key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]*$/', 'max:190'], 'field_group_id' => ['nullable', 'integer', 'exists:iso_catalog_field_groups,id'], 'data_type' => ['required', 'regex:/^(string(:20|:50|:100|:255)?|text|integer|decimal|date|datetime|boolean|enum|relation(:users|:departments|:processes)?|attachment|json)$/'], 'required_rule' => ['required', Rule::in(['always', 'conditional', 'optional'])], 'required_condition' => ['nullable', 'required_if:required_rule,conditional', 'prohibited_unless:required_rule,conditional', 'string', 'max:255', 'regex:/^(status_in|module_in|[a-z][a-z0-9_]*_in|required_unless_set|set_together)\([A-Za-z0-9_., -]+\)$/'], 'validation_parameters' => ['nullable', 'array', function ($attribute, $value, $fail) { foreach (array_keys((array)$value) as $ruleId) if (!preg_match('/^VR-\d{3}$/', (string)$ruleId)) { $fail(__('flinkiso_catalog.invalid_validation_parameters')); return; } }], 'validation_parameters.*' => ['array'], 'reusable_scope' => ['required', Rule::in(['common', 'standard', 'module'])], 'locale_coverage' => ['nullable', 'array'], 'locale_coverage.*' => ['string', Rule::in(['en', 'ar', 'el', 'ur'])], 'rtl_rendering' => ['sometimes', 'boolean'], 'relation_target' => ['nullable', Rule::in(['users', 'departments', 'processes']), function ($attribute, $value, $fail) { if (str_starts_with((string)$this->input('data_type'), 'relation') && !$value) $fail(__('validation.required', ['attribute' => __('flinkiso_catalog.field_labels.relation_target')])); }], 'status' => ['required', Rule::in(['proposed', 'active', 'inactive', 'retired'])], 'module_key' => ['nullable', 'string', 'max:100'], 'standard_code' => ['nullable', 'string', 'exists:iso_catalog_standards,code'], 'lookup_key' => ['nullable', 'required_if:data_type,enum', Rule::exists('iso_catalog_lookups', 'technical_key')->where('is_active', true)], 'display_order' => ['sometimes', 'integer', 'min:0'], 'clause_ids' => ['sometimes', 'array'], 'clause_ids.*' => ['integer', 'exists:iso_catalog_clauses,id'], 'edition_ids' => ['sometimes', 'array'], 'edition_ids.*' => ['integer', 'exists:iso_catalog_editions,id'], 'validation_rule_ids' => ['sometimes', 'array'], 'validation_rule_ids.*' => ['integer', 'exists:iso_catalog_validation_rules,id']],
            'lookups' => $keyRules + ['label_key' => ['required', 'array'], 'label_key.en' => ['required', 'string', 'max:190'], 'label_key.*' => ['nullable', 'string', 'max:190'], 'version' => ['sometimes', 'integer', 'min:1'], 'is_active' => ['sometimes', 'boolean']],
            'lookup-values' => ['lookup_id' => ['required', 'integer', 'exists:iso_catalog_lookups,id'], 'value_key' => $this->updating ? ['prohibited'] : ['required', 'string', 'max:100', Rule::unique('iso_catalog_lookup_values', 'value_key')->where(fn($q) => $q->where('lookup_id', $this->input('lookup_id')))], 'label_key' => ['required', 'array'], 'label_key.en' => ['required', 'string', 'max:190'], 'label_key.*' => ['nullable', 'string', 'max:190'], 'sort_order' => ['sometimes', 'integer', 'min:0'], 'is_active' => ['sometimes', 'boolean']],
            'validation-rules' => $keyRules + ['rule_type' => ['required', 'string', 'max:64'], 'description' => ['nullable', 'string', 'max:5000'], 'default_message_key' => ['nullable', 'string', 'max:190'], 'parameters' => ['nullable', 'array'], 'status' => ['required', Rule::in(['active', 'inactive', 'retired'])]],
            default => [],
        };
    }

    private function keyRules(): array
    {
        $identity = ['standards' => ['code', 'iso_catalog_standards', 32], 'modules' => ['technical_key', 'iso_catalog_modules', 100], 'field-groups' => ['technical_key', 'iso_catalog_field_groups', 100], 'fields' => ['technical_key', 'iso_catalog_fields', 120], 'lookups' => ['technical_key', 'iso_catalog_lookups', 100], 'validation-rules' => ['rule_id', 'iso_catalog_validation_rules', 32]][$this->entity] ?? null;
        if (!$identity) return [];
        [$key, $table, $max] = $identity;
        $rule = ['required', 'string', 'max:'.$max, 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/'];
        if (!$this->updating) $rule[] = Rule::unique($table, $key);
        return [$key => $rule];
    }
}

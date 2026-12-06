<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogField;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class FieldController extends CatalogAdminController
{
    protected string $entity = 'fields';
    protected string $modelClass = IsoCatalogField::class;
    protected string $routeName = 'iso-catalog.admin.fields';
    protected string $singular = 'field';
    protected string $titleKey = 'flinkiso_catalog.fields';
    protected array $columns = ['technical_key', 'label_key', 'module_key', 'data_type', 'required_rule', 'status'];
    protected array $searchable = ['technical_key', 'label_key', 'label_en', 'module_key'];
    protected array $filterable = ['field_group_id', 'module_key', 'standard_code', 'status'];
    protected array $showRelations = ['fieldGroup', 'validationRules', 'clauses', 'editions'];
    protected array $jsonFields = ['validation_parameters', 'locale_coverage', 'reporting_meta'];
    protected string $orderColumn = 'display_order';

    protected array $fields = [
        ['name' => 'technical_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.technical_key', 'required' => true, 'identity' => true],
        ['name' => 'label_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.label_key', 'required' => true],
        ['name' => 'label_en', 'type' => 'text', 'label' => 'English label'],
        ['name' => 'field_group_id', 'type' => 'select', 'options' => 'field_groups', 'label' => 'flinkiso_catalog.field_labels.field_group_id'],
        ['name' => 'data_type', 'type' => 'select', 'options' => 'data_types', 'label' => 'flinkiso_catalog.field_labels.data_type', 'required' => true],
        ['name' => 'required_rule', 'type' => 'select', 'options' => 'required_rules', 'label' => 'flinkiso_catalog.field_labels.required_rule', 'required' => true],
        ['name' => 'required_condition', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.required_condition'],
        ['name' => 'validation_parameters', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.validation_parameters'],
        ['name' => 'reusable_scope', 'type' => 'select', 'options' => 'reusable_scopes', 'label' => 'flinkiso_catalog.field_labels.reusable_scope', 'required' => true],
        ['name' => 'locale_coverage', 'type' => 'multiselect', 'options' => 'locales', 'label' => 'flinkiso_catalog.field_labels.locale_coverage'],
        ['name' => 'rtl_rendering', 'type' => 'checkbox', 'label' => 'flinkiso_catalog.field_labels.rtl_rendering'],
        ['name' => 'status', 'type' => 'select', 'options' => 'field_statuses', 'label' => 'flinkiso_catalog.field_labels.status'],
        ['name' => 'module_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.module_key'],
        ['name' => 'standard_code', 'type' => 'select', 'options' => 'standard_codes', 'label' => 'flinkiso_catalog.field_labels.standard_code'],
        ['name' => 'edition_applicability', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.edition_applicability'],
        ['name' => 'lookup_key', 'type' => 'select', 'options' => 'lookups', 'label' => 'flinkiso_catalog.field_labels.lookup_key'],
        ['name' => 'relation_target', 'type' => 'select', 'options' => 'relation_targets', 'label' => 'flinkiso_catalog.field_labels.relation_target'],
        ['name' => 'legacy_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.legacy_key'],
        ['name' => 'clause_verification', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.clause_verification'],
        ['name' => 'verification_level', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.verification_level'],
        ['name' => 'permission_family', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.permission_family'],
        ['name' => 'edit_permission', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.edit_permission'],
        ['name' => 'record_scope_rule', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.record_scope_rule'],
        ['name' => 'report_usage', 'type' => 'textarea', 'label' => 'flinkiso_catalog.field_labels.report_usage'],
        ['name' => 'greek_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.greek_key'],
        ['name' => 'help_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.help_key'],
        ['name' => 'help_source_en', 'type' => 'textarea', 'label' => 'English help text'],
        ['name' => 'greek_coverage', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.greek_coverage'],
        ['name' => 'notes', 'type' => 'textarea', 'label' => 'flinkiso_catalog.field_labels.notes'],
        ['name' => 'display_order', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.display_order'],
        ['name' => 'default_value', 'type' => 'textarea', 'label' => 'Default value'],
        ['name' => 'editable', 'type' => 'checkbox', 'label' => 'Editable'],
        ['name' => 'visibility_rule', 'type' => 'text', 'label' => 'Visibility rule'],
        ['name' => 'lookup_source', 'type' => 'text', 'label' => 'Lookup source'],
        ['name' => 'reporting_meta', 'type' => 'json', 'label' => 'Reporting metadata (JSON)'],
        ['name' => 'import_export_key', 'type' => 'text', 'label' => 'Import/export key'],
        ['name' => 'version', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.version'],
        ['name' => 'audit_required', 'type' => 'checkbox', 'label' => 'Audit required'],
        ['name' => 'write_policy', 'type' => 'select', 'options' => 'write_policies', 'label' => 'Write policy'],
        ['name' => 'import_api_rule', 'type' => 'select', 'options' => 'import_api_rules', 'label' => 'Import/API rule'],
        ['name' => 'clause_ids', 'type' => 'multiselect', 'options' => 'clauses', 'label' => 'flinkiso_catalog.field_labels.clause_ids'],
        ['name' => 'edition_ids', 'type' => 'multiselect', 'options' => 'editions', 'label' => 'flinkiso_catalog.field_labels.edition_ids'],
        ['name' => 'validation_rule_ids', 'type' => 'multiselect', 'options' => 'validation_rules', 'label' => 'flinkiso_catalog.field_labels.validation_rule_ids'],
    ];

    protected function rules(?Model $record): array
    {
        $identity = $record
            ? ['prohibited']
            : ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', Rule::unique('iso_catalog_fields', 'technical_key')];

        return [
            'technical_key' => $identity,
            'label_key' => ['required', 'string', 'max:190', 'regex:/^[a-z][a-z0-9_.-]*$/'],
            'label_en' => ['nullable', 'string', 'max:255'],
            'field_group_id' => ['nullable', 'integer', 'exists:iso_catalog_field_groups,id'],
            'data_type' => ['required', 'regex:/^(string(:20|:50|:100|:255)?|text|integer|decimal|date|datetime|boolean|enum|relation(:users|:departments|:processes)?|attachment|json)$/'],
            'required_rule' => ['required', Rule::in(['always', 'conditional', 'optional'])],
            'required_condition' => ['nullable', 'string', 'max:255'],
            'validation_parameters' => ['nullable', 'array'],
            'reusable_scope' => ['required', Rule::in(['common', 'standard', 'module'])],
            'locale_coverage' => ['nullable', 'array'],
            'locale_coverage.*' => ['string', Rule::in(['en', 'ar', 'el', 'ur'])],
            'rtl_rendering' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(['proposed', 'active', 'inactive', 'retired'])],
            'module_key' => ['nullable', 'string', 'max:100'],
            'standard_code' => ['nullable', 'string', 'exists:iso_catalog_standards,code'],
            'edition_applicability' => ['nullable', 'string', 'max:190'],
            'lookup_key' => ['nullable', 'string', 'max:100', 'exists:iso_catalog_lookups,technical_key'],
            'relation_target' => ['nullable', Rule::in(['users', 'departments', 'processes'])],
            'legacy_key' => ['nullable', 'string', 'max:120'],
            'clause_verification' => ['nullable', 'string', 'max:32'],
            'verification_level' => ['nullable', 'string', 'max:32'],
            'permission_family' => ['nullable', 'string', 'max:64'],
            'edit_permission' => ['nullable', 'string', 'max:100'],
            'record_scope_rule' => ['nullable', 'string', 'max:190'],
            'report_usage' => ['nullable', 'string'],
            'greek_key' => ['nullable', 'string', 'max:190'],
            'help_key' => ['nullable', 'string', 'max:190'],
            'help_source_en' => ['nullable', 'string'],
            'greek_coverage' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string'],
            'display_order' => ['sometimes', 'integer', 'min:0'],
            'default_value' => ['nullable', 'string'],
            'editable' => ['sometimes', 'boolean'],
            'visibility_rule' => ['nullable', 'string', 'max:255'],
            'lookup_source' => ['nullable', 'string', 'max:60'],
            'reporting_meta' => ['nullable', 'array'],
            'import_export_key' => ['nullable', 'string', 'max:100', Rule::unique('iso_catalog_fields', 'import_export_key')->ignore($record?->getKey())],
            'version' => ['sometimes', 'integer', 'min:1'],
            'audit_required' => ['sometimes', 'boolean'],
            'write_policy' => ['sometimes', Rule::in(['ordinary', 'workflow_only', 'system_only'])],
            'import_api_rule' => ['sometimes', Rule::in(['validate_as_user_input', 'reject', 'ignore'])],
            'clause_ids' => ['sometimes', 'array'],
            'clause_ids.*' => ['integer', 'exists:iso_catalog_clauses,id'],
            'edition_ids' => ['sometimes', 'array'],
            'edition_ids.*' => ['integer', 'exists:iso_catalog_editions,id'],
            'validation_rule_ids' => ['sometimes', 'array'],
            'validation_rule_ids.*' => ['integer', 'exists:iso_catalog_validation_rules,id'],
        ];
    }

    protected function defaults(): array
    {
        return [
            'data_type' => 'string', 'required_rule' => 'optional', 'reusable_scope' => 'module',
            'status' => 'proposed', 'rtl_rendering' => false, 'display_order' => 0, 'version' => 1,
            'editable' => true, 'audit_required' => true, 'write_policy' => 'ordinary',
            'import_api_rule' => 'validate_as_user_input',
        ];
    }

    protected function prepareData(array $data, ?Model $record): array
    {
        // Pivot/relation inputs are synchronized after the row is saved.
        unset($data['clause_ids'], $data['edition_ids'], $data['validation_rule_ids']);

        foreach (['validation_parameters', 'locale_coverage', 'reporting_meta'] as $jsonColumn) {
            if (isset($data[$jsonColumn]) && is_string($data[$jsonColumn])) {
                $decoded = json_decode($data[$jsonColumn], true);
                $data[$jsonColumn] = is_array($decoded) ? $decoded : null;
            }
        }
        foreach (['rtl_rendering', 'editable', 'audit_required'] as $bool) {
            if (array_key_exists($bool, $data)) $data[$bool] = (bool) $data[$bool];
        }
        if (isset($data['data_type']) && $data['data_type'] === 'relation' && !empty($data['relation_target'])) {
            $data['data_type'] = 'relation:' . $data['relation_target'];
        }
        if ($record === null) {
            // Working copy: new fields never reach runtime forms until publish.
            $data['status'] = 'proposed';
        } elseif (isset($data['status']) && $data['status'] === 'active' && $record->status !== 'active') {
            // Only publication activates proposed fields; edits cannot bypass the version lifecycle.
            unset($data['status']);
        }
        return $data;
    }

    protected function afterSave(Model $record, array $requestData, bool $created): void
    {
        if (array_key_exists('clause_ids', $requestData)) $record->clauses()->sync(array_map('intval', (array) $requestData['clause_ids']));
        if (array_key_exists('edition_ids', $requestData)) $record->editions()->sync(array_map('intval', (array) $requestData['edition_ids']));
        if (array_key_exists('validation_rule_ids', $requestData)) $record->validationRules()->sync(array_map('intval', (array) $requestData['validation_rule_ids']));
    }

    protected function deleteRecord(Model $record): void
    {
        // M12.1 contract: fields are retired, never hard-deleted.
        if ($record->status !== 'retired') {
            $record->status = 'retired';
            $record->retired_at = now();
            $record->save();
        }
    }
}

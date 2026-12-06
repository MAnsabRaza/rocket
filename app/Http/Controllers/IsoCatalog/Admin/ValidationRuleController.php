<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ValidationRuleController extends CatalogAdminController
{
    protected string $entity = 'validation-rules';
    protected string $modelClass = IsoCatalogValidationRule::class;
    protected string $routeName = 'iso-catalog.admin.validation-rules';
    protected string $singular = 'validation_rule';
    protected string $titleKey = 'flinkiso_catalog.validation-rules';
    protected array $columns = ['rule_id', 'rule_type', 'status'];
    protected array $searchable = ['rule_id', 'rule_type'];
    protected array $filterable = ['status'];
    protected array $showRelations = ['fields'];
    protected array $jsonFields = ['parameters'];
    protected array $fields = [
        ['name' => 'rule_id', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.rule_id', 'required' => true, 'identity' => true],
        ['name' => 'rule_type', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.rule_type', 'required' => true],
        ['name' => 'description', 'type' => 'textarea', 'label' => 'Description'],
        ['name' => 'default_message_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.default_message_key'],
        ['name' => 'parameters', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.parameters'],
        ['name' => 'status', 'type' => 'select', 'options' => 'rule_statuses', 'label' => 'flinkiso_catalog.field_labels.status'],
    ];

    protected function rules(?Model $record): array
    {
        $identity = $record
            ? ['prohibited']
            : ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', Rule::unique('iso_catalog_validation_rules', 'rule_id')];

        return [
            'rule_id' => $identity,
            'rule_type' => ['required', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:5000'],
            'default_message_key' => ['nullable', 'string', 'max:190'],
            'parameters' => ['nullable', 'array'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'retired'])],
        ];
    }

    protected function defaults(): array
    {
        return ['status' => 'active', 'parameters' => []];
    }

    protected function prepareData(array $data, ?Model $record): array
    {
        if (isset($data['parameters']) && is_string($data['parameters'])) {
            $decoded = json_decode($data['parameters'], true);
            $data['parameters'] = is_array($decoded) ? $decoded : null;
        }
        return $data;
    }

    protected function deleteRecord(Model $record): void
    {
        if ($record->fields()->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        $record->delete();
    }
}

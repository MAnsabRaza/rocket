<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogDependency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class DependencyController extends CatalogAdminController
{
    protected string $entity = 'dependencies';
    protected string $modelClass = IsoCatalogDependency::class;
    protected string $routeName = 'iso-catalog.admin.dependencies';
    protected string $singular = 'dependency';
    protected string $titleKey = 'flinkiso_catalog.dependencies';
    protected array $columns = ['dependency_key', 'source_field_id', 'target_field_id', 'action', 'status'];
    protected array $searchable = ['dependency_key', 'condition_expression'];
    protected array $filterable = ['action', 'status', 'source_field_id', 'target_field_id'];
    protected array $showRelations = ['sourceField', 'targetField'];
    protected array $jsonFields = ['parameters'];
    protected array $fields = [
        ['name' => 'dependency_key', 'type' => 'text', 'label' => 'Dependency key', 'required' => true, 'identity' => true],
        ['name' => 'source_field_id', 'type' => 'select', 'options' => 'fields', 'label' => 'Source field', 'required' => true],
        ['name' => 'target_field_id', 'type' => 'select', 'options' => 'fields', 'label' => 'Target field'],
        ['name' => 'condition_expression', 'type' => 'text', 'label' => 'Condition expression', 'required' => true],
        ['name' => 'action', 'type' => 'select', 'options' => 'dependency_actions', 'label' => 'Action', 'required' => true],
        ['name' => 'parameters', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.parameters'],
        ['name' => 'status', 'type' => 'select', 'options' => 'rule_statuses', 'label' => 'flinkiso_catalog.field_labels.status'],
    ];

    protected function rules(?Model $record): array
    {
        $identity = $record
            ? ['prohibited']
            : ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', Rule::unique('iso_catalog_dependencies', 'dependency_key')];

        return [
            'dependency_key' => $identity,
            'source_field_id' => ['required', 'integer', 'exists:iso_catalog_fields,id'],
            'target_field_id' => ['nullable', 'integer', 'exists:iso_catalog_fields,id', 'different:source_field_id'],
            'condition_expression' => ['required', 'string', 'max:255'],
            'action' => ['required', Rule::in(['show', 'hide', 'require', 'optional', 'enable', 'disable'])],
            'parameters' => ['nullable', 'array'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'retired'])],
        ];
    }

    protected function defaults(): array
    {
        return ['action' => 'require', 'status' => 'active'];
    }

    protected function prepareData(array $data, ?Model $record): array
    {
        if (isset($data['parameters']) && is_string($data['parameters'])) {
            $decoded = json_decode($data['parameters'], true);
            $data['parameters'] = is_array($decoded) ? $decoded : null;
        }
        return $data;
    }
}

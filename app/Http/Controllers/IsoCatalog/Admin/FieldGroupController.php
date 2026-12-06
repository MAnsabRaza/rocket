<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogFieldGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FieldGroupController extends CatalogAdminController
{
    protected string $entity = 'field-groups';
    protected string $modelClass = IsoCatalogFieldGroup::class;
    protected string $routeName = 'iso-catalog.admin.field-groups';
    protected string $singular = 'field_group';
    protected string $titleKey = 'flinkiso_catalog.field-groups';
    protected array $columns = ['technical_key', 'module_id', 'name', 'display_order'];
    protected array $searchable = ['technical_key'];
    protected array $filterable = ['module_id'];
    protected array $showRelations = ['module'];
    protected array $jsonFields = ['name'];
    protected array $fields = [
        ['name' => 'technical_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.technical_key', 'required' => true],
        ['name' => 'module_id', 'type' => 'select', 'options' => 'modules', 'label' => 'flinkiso_catalog.field_labels.module_id'],
        ['name' => 'name', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.name', 'required' => true],
        ['name' => 'display_order', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.display_order'],
    ];

    protected function rules(?Model $record): array
    {
        return [
            'technical_key' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', Rule::unique('iso_catalog_field_groups', 'technical_key')->ignore($record?->getKey())],
            'module_id' => ['nullable', 'integer', 'exists:iso_catalog_modules,id'],
            'name' => ['required', 'array'],
            'name.en' => ['required', 'string', 'max:190'],
            'name.*' => ['nullable', 'string', 'max:190'],
            'display_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    protected function defaults(): array
    {
        return ['name' => ['en' => ''], 'display_order' => 0];
    }

    protected function deleteRecord(Model $record): void
    {
        if ($record->fields()->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        $record->delete();
    }
}

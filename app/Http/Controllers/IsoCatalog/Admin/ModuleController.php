<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogModule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ModuleController extends CatalogAdminController
{
    protected string $entity = 'modules';
    protected string $modelClass = IsoCatalogModule::class;
    protected string $routeName = 'iso-catalog.admin.modules';
    protected string $singular = 'module';
    protected string $titleKey = 'flinkiso_catalog.modules';
    protected array $columns = ['technical_key', 'name', 'is_active'];
    protected array $searchable = ['technical_key'];
    protected array $filterable = ['is_active'];
    protected array $jsonFields = ['name', 'description'];
    protected array $fields = [
        ['name' => 'technical_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.technical_key', 'required' => true],
        ['name' => 'name', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.name', 'required' => true],
        ['name' => 'description', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.description'],
        ['name' => 'is_active', 'type' => 'checkbox', 'label' => 'flinkiso_catalog.field_labels.is_active'],
    ];

    protected function rules(?Model $record): array
    {
        return [
            'technical_key' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', Rule::unique('iso_catalog_modules', 'technical_key')->ignore($record?->getKey())],
            'name' => ['required', 'array'],
            'name.en' => ['required', 'string', 'max:190'],
            'name.*' => ['nullable', 'string', 'max:190'],
            'description' => ['nullable', 'array'],
            'description.*' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function defaults(): array
    {
        return ['is_active' => true, 'name' => ['en' => '']];
    }

    protected function prepareData(array $data, ?Model $record): array
    {
        if (array_key_exists('is_active', $data)) $data['is_active'] = (bool) $data['is_active'];
        return $data;
    }

    protected function deleteRecord(Model $record): void
    {
        if ($record->fieldGroups()->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        $record->delete();
    }
}

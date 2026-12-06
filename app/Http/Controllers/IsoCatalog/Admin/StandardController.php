<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StandardController extends CatalogAdminController
{
    protected string $entity = 'standards';
    protected string $modelClass = IsoCatalogStandard::class;
    protected string $routeName = 'iso-catalog.admin.standards';
    protected string $singular = 'standard';
    protected string $titleKey = 'flinkiso_catalog.standards';
    protected array $columns = ['code', 'title', 'is_active'];
    protected array $searchable = ['code', 'title'];
    protected array $filterable = ['is_active'];
    protected array $fields = [
        ['name' => 'code', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.code', 'required' => true],
        ['name' => 'title', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.title', 'required' => true],
        ['name' => 'is_active', 'type' => 'checkbox', 'label' => 'flinkiso_catalog.field_labels.is_active'],
    ];

    protected function rules(?Model $record): array
    {
        return [
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', Rule::unique('iso_catalog_standards', 'code')->ignore($record?->getKey())],
            'title' => ['required', 'string', 'max:190'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function defaults(): array
    {
        return ['is_active' => true];
    }

    protected function prepareData(array $data, ?Model $record): array
    {
        if (array_key_exists('is_active', $data)) $data['is_active'] = (bool) $data['is_active'];
        return $data;
    }

    protected function deleteRecord(Model $record): void
    {
        if (IsoCatalogEdition::where('standard_id', $record->getKey())->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        if (IsoCatalogVersion::where('standard_id', $record->getKey())->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_after_publish')]);
        }
        $record->delete();
    }
}

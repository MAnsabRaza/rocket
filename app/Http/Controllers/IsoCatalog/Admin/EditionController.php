<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EditionController extends CatalogAdminController
{
    protected string $entity = 'editions';
    protected string $modelClass = IsoCatalogEdition::class;
    protected string $routeName = 'iso-catalog.admin.editions';
    protected string $singular = 'edition';
    protected string $titleKey = 'flinkiso_catalog.editions';
    protected array $columns = ['standard_id', 'version_year', 'published_date', 'status'];
    protected array $searchable = ['status'];
    protected array $filterable = ['standard_id', 'status'];
    protected array $showRelations = ['standard'];
    protected array $fields = [
        ['name' => 'standard_id', 'type' => 'select', 'options' => 'standards', 'label' => 'flinkiso_catalog.field_labels.standard_id', 'required' => true],
        ['name' => 'version_year', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.version_year', 'required' => true],
        ['name' => 'published_date', 'type' => 'date', 'label' => 'flinkiso_catalog.field_labels.published_date'],
        ['name' => 'status', 'type' => 'select', 'options' => 'edition_statuses', 'label' => 'flinkiso_catalog.field_labels.status'],
    ];

    protected function rules(?Model $record): array
    {
        return [
            'standard_id' => ['required', 'integer', 'exists:iso_catalog_standards,id'],
            'version_year' => ['required', 'integer', 'between:1900,2200', Rule::unique('iso_catalog_editions', 'version_year')
                ->where(fn ($q) => $q->where('standard_id', request()->input('standard_id')))->ignore($record?->getKey())],
            'published_date' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'proposed', 'retired'])],
        ];
    }

    protected function defaults(): array
    {
        return ['status' => 'active'];
    }

    protected function deleteRecord(Model $record): void
    {
        if (IsoCatalogClause::where('edition_id', $record->getKey())->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        if ($record->fields()->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        $record->delete();
    }
}

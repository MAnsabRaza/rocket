<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogEdition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClauseController extends CatalogAdminController
{
    protected string $entity = 'clauses';
    protected string $modelClass = IsoCatalogClause::class;
    protected string $routeName = 'iso-catalog.admin.clauses';
    protected string $singular = 'clause';
    protected string $titleKey = 'flinkiso_catalog.clauses';
    protected array $columns = ['edition_id', 'clause_number', 'title', 'structure_verified_status'];
    protected array $searchable = ['clause_number'];
    protected array $filterable = ['edition_id', 'structure_verified_status'];
    protected array $showRelations = ['edition.standard'];
    protected array $jsonFields = ['title'];
    protected array $fields = [
        ['name' => 'edition_id', 'type' => 'select', 'options' => 'editions', 'label' => 'flinkiso_catalog.field_labels.edition_id', 'required' => true],
        ['name' => 'clause_number', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.clause_number', 'required' => true],
        ['name' => 'title', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.title'],
        ['name' => 'structure_verified_status', 'type' => 'select', 'options' => 'verification_statuses', 'label' => 'flinkiso_catalog.field_labels.structure_verified_status'],
    ];

    protected function rules(?Model $record): array
    {
        return [
            'edition_id' => ['required', 'integer', 'exists:iso_catalog_editions,id'],
            'clause_number' => ['required', 'string', 'max:32', Rule::unique('iso_catalog_clauses', 'clause_number')
                ->where(fn ($q) => $q->where('edition_id', request()->input('edition_id')))->ignore($record?->getKey())],
            'title' => ['nullable', 'array'],
            'title.*' => ['nullable', 'string', 'max:190'],
            'structure_verified_status' => ['sometimes', Rule::in(['unverified', 'verified', 'not_applicable'])],
        ];
    }

    protected function defaults(): array
    {
        return ['structure_verified_status' => 'unverified', 'title' => ['en' => '']];
    }

    protected function deleteRecord(Model $record): void
    {
        if ($record->fields()->exists() || $record->equivalents()->exists() || $record->equivalentTo()->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        $record->delete();
    }
}

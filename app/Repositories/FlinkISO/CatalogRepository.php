<?php

namespace App\Repositories\FlinkISO;

use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogVersion;
use App\Models\IsoCatalogValidationRule;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogLookupValue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Auth\Access\AuthorizationException;

/** Query and publication boundary for the M12 catalog. */
class CatalogRepository
{
    /** Resolve only catalog entity names explicitly supported by the admin UI. */
    private const ENTITIES = [
        'standards' => IsoCatalogStandard::class,
        'editions' => IsoCatalogEdition::class,
        'clauses' => IsoCatalogClause::class,
        'modules' => IsoCatalogModule::class,
        'field-groups' => IsoCatalogFieldGroup::class,
        'fields' => IsoCatalogField::class,
        'lookups' => IsoCatalogLookup::class,
        'lookup-values' => IsoCatalogLookupValue::class,
        'validation-rules' => IsoCatalogValidationRule::class,
    ];

    private const IMMUTABLE_KEYS = [
        'standards' => 'code', 'editions' => 'version_year', 'clauses' => 'clause_number',
        'modules' => 'technical_key', 'field-groups' => 'technical_key', 'fields' => 'technical_key',
        'lookups' => 'technical_key', 'lookup-values' => 'value_key', 'validation-rules' => 'rule_id',
    ];

    public function queryEntity(string $entity): Builder
    {
        $class = self::ENTITIES[$entity] ?? throw new \InvalidArgumentException('Unsupported ISO catalog entity.');
        return $class::query();
    }

    public function paginateEntity(string $entity, ?string $search = null, array $filters = [], int $perPage = 25)
    {
        $query = $this->queryEntity($entity);
        $searchable = match ($entity) {
            'standards' => ['code', 'title'], 'editions' => ['version_year', 'status'], 'clauses' => ['clause_number', 'title'],
            'modules', 'field-groups' => ['technical_key', 'name'], 'fields' => ['technical_key', 'label_key', 'label_en'],
            'lookups' => ['technical_key', 'label_key'],
            'lookup-values' => ['value_key', 'label_key'], 'validation-rules' => ['rule_id', 'rule_type', 'description'], default => [],
        };
        if ($search !== null && trim($search) !== '') $query->where(function (Builder $q) use ($search, $searchable) {
            foreach ($searchable as $index => $column) $index ? $q->orWhere($column, 'like', '%' . trim($search) . '%') : $q->where($column, 'like', '%' . trim($search) . '%');
        });
        $filterColumns = match ($entity) {
            'editions' => ['standard_id', 'status'], 'clauses' => ['edition_id', 'structure_verified_status'], 'field-groups' => ['module_id'],
            'fields' => ['field_group_id', 'module_key', 'standard_code', 'status'], 'lookup-values' => ['lookup_id', 'is_active'],
            'standards', 'modules', 'lookups' => ['is_active'], 'validation-rules' => ['status'], default => [],
        };
        foreach ($filterColumns as $column) if (isset($filters[$column])) {
            if ($entity === 'clauses' && $column === 'structure_verified_status' && isset($filters['status'])) $query->where($column, $filters['status']);
            else $query->where($column, $filters[$column]);
        }
        $order = match ($entity) {
            'standards' => ['code', 'asc'], 'editions' => ['version_year', 'asc'], 'clauses' => ['clause_number', 'asc'],
            'fields', 'field-groups' => ['display_order', 'asc'], 'modules' => ['technical_key', 'asc'],
            'lookups' => ['technical_key', 'asc'], 'lookup-values' => ['sort_order', 'asc'], 'validation-rules' => ['rule_id', 'asc'], default => ['id', 'desc'],
        };
        return $query->orderBy($order[0], $order[1])->paginate(min(max($perPage, 1), 100))->withQueryString();
    }

    public function findEntity(string $entity, int $id): Model
    {
        return $this->queryEntity($entity)->findOrFail($id);
    }

    public function createEntity(string $entity, array $attributes): Model
    {
        Gate::authorize('admin_iso_catalog_manage');
        $class = self::ENTITIES[$entity] ?? throw new \InvalidArgumentException('Unsupported ISO catalog entity.');
        return DB::transaction(function () use ($entity, $attributes, $class) {
            $model = new $class();
            $values = $this->allowedAttributes($entity, $attributes);
            // Newly authored fields stay out of the runtime form until a catalog publish.
            if ($entity === 'fields') {
                $values['status'] = 'proposed';
                if (($values['data_type'] ?? null) === 'relation' && !empty($values['relation_target'])) $values['data_type'] = 'relation:' . $values['relation_target'];
            }
            $model->fill($values);
            $model->save();
            $this->syncFieldRelations($entity, $model, $attributes);
            return $model->fresh();
        });
    }

    public function updateEntity(string $entity, int $id, array $attributes): Model
    {
        Gate::authorize('admin_iso_catalog_manage');
        return DB::transaction(function () use ($entity, $id, $attributes) {
            $model = $this->queryEntity($entity)->whereKey($id)->lockForUpdate()->firstOrFail();
            $key = self::IMMUTABLE_KEYS[$entity] ?? null;
            if ($key !== null && array_key_exists($key, $attributes) && (string)$attributes[$key] !== (string)$model->{$key}) {
                throw \Illuminate\Validation\ValidationException::withMessages([$key => __('flinkiso_catalog.technical_key_immutable')]);
            }
            $clean = $this->allowedAttributes($entity, $attributes, false);
            if ($entity === 'fields' && ($clean['data_type'] ?? null) === 'relation' && !empty($clean['relation_target'])) $clean['data_type'] = 'relation:' . $clean['relation_target'];
            foreach (['name', 'description', 'title', 'label_key'] as $localizedColumn) {
                if (isset($clean[$localizedColumn]) && is_array($clean[$localizedColumn]) && is_array($model->{$localizedColumn})) {
                    // Admin edits must not silently delete or replace the frozen Greek locale.
                    if (array_key_exists('el', $model->{$localizedColumn})) $clean[$localizedColumn]['el'] = $model->{$localizedColumn}['el'];
                    $clean[$localizedColumn] = array_replace($model->{$localizedColumn}, $clean[$localizedColumn]);
                }
            }
            $model->fill($clean);
            $model->save();
            $this->syncFieldRelations($entity, $model, $attributes);
            return $model->fresh();
        });
    }

    public function deleteEntity(string $entity, int $id): void
    {
        Gate::authorize('admin_iso_catalog_manage');
        $model = $this->findEntity($entity, $id);
        if (IsoCatalogVersion::where('status', 'published')->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_after_publish')]);
        }
        $relations = match ($entity) {
            'standards' => ['editions'], 'editions' => ['clauses', 'fields'], 'clauses' => ['fields', 'equivalents', 'equivalentTo'],
            'modules' => ['fieldGroups'], 'field-groups' => ['fields'], 'fields' => ['editions', 'clauses', 'validationRules', 'dependencies', 'dependedOnBy'],
            'lookups' => ['values'], 'validation-rules' => ['fields'], default => [],
        };
        foreach ($relations as $relation) if ($model->{$relation}()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        if ($entity === 'lookups' && IsoCatalogField::where('lookup_key', $model->technical_key)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        $model->delete();
    }

    public function formOptions(): array
    {
        return [
            'standards' => IsoCatalogStandard::orderBy('code')->get(),
            'editions' => IsoCatalogEdition::with('standard')->orderByDesc('version_year')->get(),
            'clauses' => IsoCatalogClause::with('edition.standard')->orderBy('clause_number')->get(),
            'modules' => IsoCatalogModule::orderBy('technical_key')->get(),
            'field_groups' => IsoCatalogFieldGroup::orderBy('technical_key')->get(),
            'fields' => IsoCatalogField::orderBy('technical_key')->get(),
            'lookups' => IsoCatalogLookup::orderBy('technical_key')->get(),
            'validation_rules' => IsoCatalogValidationRule::orderBy('rule_id')->get(),
        ];
    }

    private function allowedAttributes(string $entity, array $data, bool $creating = true): array
    {
        $columns = [
            'standards' => ['code', 'title', 'is_active'],
            'editions' => ['standard_id', 'version_year', 'published_date', 'status'],
            'clauses' => ['edition_id', 'clause_number', 'title', 'structure_verified_status'],
            'modules' => ['technical_key', 'name', 'description', 'is_active'],
            'field-groups' => ['technical_key', 'module_id', 'name', 'display_order'],
            'fields' => ['technical_key', 'label_key', 'field_group_id', 'data_type', 'required_rule', 'required_condition', 'validation_parameters', 'reusable_scope', 'locale_coverage', 'rtl_rendering', 'status', 'label_en', 'module_key', 'standard_code', 'edition_applicability', 'lookup_key', 'relation_target', 'legacy_key', 'clause_verification', 'verification_level', 'permission_family', 'edit_permission', 'record_scope_rule', 'report_usage', 'greek_key', 'help_key', 'greek_coverage', 'notes', 'display_order'],
            'lookups' => ['technical_key', 'label_key', 'version', 'is_active'],
            'lookup-values' => ['lookup_id', 'value_key', 'label_key', 'sort_order', 'is_active'],
            'validation-rules' => ['rule_id', 'rule_type', 'description', 'default_message_key', 'parameters', 'status'],
        ];
        $allowed = $columns[$entity] ?? throw new \InvalidArgumentException('Unsupported ISO catalog entity.');
        $key = self::IMMUTABLE_KEYS[$entity] ?? null;
        if (!$creating && $key) $allowed = array_values(array_diff($allowed, [$key]));
        return array_intersect_key($data, array_flip($allowed));
    }

    private function syncFieldRelations(string $entity, Model $model, array $attributes): void
    {
        if ($entity !== 'fields') return;
        if (array_key_exists('clause_ids', $attributes)) $model->clauses()->sync(array_map('intval', (array)$attributes['clause_ids']));
        if (array_key_exists('edition_ids', $attributes)) $model->editions()->sync(array_map('intval', (array)$attributes['edition_ids']));
        if (array_key_exists('validation_rule_ids', $attributes)) $model->validationRules()->sync(array_map('intval', (array)$attributes['validation_rule_ids']));
    }
    public function getAllStandards(bool $activeOnly = true)
    {
        return IsoCatalogStandard::query()->when($activeOnly, fn($q) => $q->active())->with('editions')->orderBy('code')->get();
    }
    public function getEditionsByStandard(int $standardId)
    {
        return IsoCatalogEdition::where('standard_id', $standardId)->orderByDesc('version_year')->get();
    }
    public function getClausesByEdition(int $editionId)
    {
        return IsoCatalogClause::where('edition_id', $editionId)->orderBy('clause_number')->get();
    }
    public function getFieldsByModule(int $moduleId)
    {
        $module = \App\Models\IsoCatalogModule::findOrFail($moduleId);
        return IsoCatalogField::active()->where(fn($q) => $q->where('module_key', $module->technical_key)->orWhere('module_key', 'ALL'))
            ->with(['fieldGroup', 'lookup.activeValues', 'validationRules'])->orderBy('display_order')->get();
    }
    public function getLookups(bool $activeOnly = true)
    {
        return IsoCatalogLookup::query()->when($activeOnly, fn($q) => $q->active())->with(['activeValues'])->orderBy('technical_key')->get();
    }
    public function getValidationRules(bool $activeOnly = true)
    {
        return IsoCatalogValidationRule::query()->when($activeOnly, fn($q) => $q->active())->orderBy('rule_id')->get();
    }

    /**
     * Publish an immutable catalog snapshot. A different authorized publisher must confirm it
     * (four-eyes rule from M11); the second actor is never inferred from role names.
     */
    public function publishCatalog(int $standardId, User $publisher, User $secondAdmin): IsoCatalogVersion
    {
        Gate::forUser($publisher)->authorize('admin_iso_catalog_publish');
        Gate::forUser($secondAdmin)->authorize('admin_iso_catalog_publish');
        if ($publisher->is($secondAdmin)) throw new AuthorizationException('Catalog publication requires a second authorized administrator.');

        return DB::transaction(function () use ($standardId, $publisher, $secondAdmin) {
            $standard = IsoCatalogStandard::whereKey($standardId)->lockForUpdate()->firstOrFail();
            DB::table('iso_catalog_fields')->where(function ($q) use ($standard) {
                $q->where('standard_code', $standard->code)->orWhere('module_key', 'ALL');
            })->where('status', 'proposed')->update(['status' => 'active', 'updated_at' => now()]);
            $snapshot = $this->snapshot($standard);
            $canonical = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $versionNo = (int)IsoCatalogVersion::where('standard_id', $standard->id)->max('version_no') + 1;
            $published = IsoCatalogVersion::create([
                'standard_id' => $standard->id, 'version_no' => $versionNo, 'status' => 'published',
                'snapshot' => $snapshot, 'content_hash' => hash('sha256', $canonical),
                'created_by' => $publisher->getAuthIdentifier(), 'published_by' => $publisher->getAuthIdentifier(),
                'confirmed_by' => $secondAdmin->getAuthIdentifier(), 'published_at' => now(),
            ]);
            \App\Models\FlinkISO\IsoAuditLog::create([
                'actor_id' => $publisher->getAuthIdentifier(), 'event' => 'catalog.version.published',
                'auditable_type' => IsoCatalogVersion::class, 'auditable_id' => $published->id,
                'after_state' => ['version_id' => $published->id, 'content_hash' => $published->content_hash], 'created_at' => now(),
            ]);
            app(\App\Services\IsoCatalog\CatalogCache::class)->bump();
            return $published;
        });
    }

    private function snapshot(IsoCatalogStandard $standard): array
    {
        return [
            'standard' => $standard->toArray(),
            'editions' => $standard->editions()->with(['clauses'])->orderBy('version_year')->get()->map(fn($edition) => [
                'edition' => $edition->toArray(), 'clauses' => $edition->clauses->toArray(),
            ])->all(),
            'modules' => DB::table('iso_catalog_modules')->orderBy('technical_key')->get()->toArray(),
            'field_groups' => DB::table('iso_catalog_field_groups')->orderBy('technical_key')->get()->toArray(),
            'fields' => DB::table('iso_catalog_fields')->where(function ($q) use ($standard) { $q->where('standard_code', $standard->code)->orWhere('module_key', 'ALL'); })->orderBy('technical_key')->get()->toArray(),
            'field_editions' => DB::table('iso_catalog_field_editions')->orderBy('field_id')->orderBy('edition_id')->get()->toArray(),
            'field_clauses' => DB::table('iso_catalog_field_clauses')->orderBy('field_id')->orderBy('clause_id')->get()->toArray(),
            'field_validation_rules' => DB::table('iso_catalog_field_validation_rules')->orderBy('field_id')->orderBy('validation_rule_id')->get()->toArray(),
            'field_dependencies' => DB::table('iso_catalog_field_dependencies')->orderBy('field_id')->orderBy('depends_on_field_id')->get()->toArray(),
            'clause_equivalences' => DB::table('iso_catalog_clause_equivalences')->orderBy('source_clause_id')->orderBy('target_clause_id')->get()->toArray(),
            'lookups' => DB::table('iso_catalog_lookups')->where('is_active', true)->orderBy('technical_key')->get()->toArray(),
            'lookup_values' => DB::table('iso_catalog_lookup_values')->where('is_active', true)->orderBy('lookup_id')->orderBy('sort_order')->get()->toArray(),
            'validation_rules' => DB::table('iso_catalog_validation_rules')->where('status', 'active')->orderBy('rule_id')->get()->toArray(),
        ];
    }
}

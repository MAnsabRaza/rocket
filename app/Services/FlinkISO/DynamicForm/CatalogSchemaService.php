<?php

namespace App\Services\FlinkISO\DynamicForm;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogVersion;
use App\Services\FlinkISO\ReferenceData\ReferenceTableResolver;
use App\Services\IsoCatalog\CatalogCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Resolves the pinned, published catalog schema for a dynamic form.
 *
 * Fields come from the same `iso_catalog_fields` data model published in the
 * immutable `iso_catalog_versions.snapshot`. The selected edition determines
 * the standard, and the latest published version for that standard is pinned
 * unless an explicit `catalog_version_id` is supplied. Results are cached under
 * `CatalogCache::stamp()`; any catalog publish bumps the stamp.
 */
class CatalogSchemaService
{
    public function __construct(private readonly CatalogCache $cache) {}

    public function pinnedVersion(int $editionId, ?int $catalogVersionId = null): ?IsoCatalogVersion
    {
        $edition = IsoCatalogEdition::findOrFail($editionId);
        if ($catalogVersionId !== null) {
            $version = IsoCatalogVersion::whereKey($catalogVersionId)->where('standard_id', $edition->standard_id)->first();
            if ($version) return $version;
        }
        return IsoCatalogVersion::where('standard_id', $edition->standard_id)
            ->where('status', 'published')
            ->orderByDesc('version_no')->orderByDesc('id')->first();
    }

    /** @return array<int, IsoCatalogField> */
    public function fieldsForModule(int $moduleId, int $editionId, ?int $catalogVersionId = null): array
    {
        $module = IsoCatalogModule::findOrFail($moduleId);
        $moduleKey = $module->technical_key;
        $version = $this->pinnedVersion($editionId, $catalogVersionId);
        $cacheKey = sprintf('dynamic_form.%s.%d.%d', $moduleKey, $editionId, $version?->id ?? 0);

        return $this->cache->remember($cacheKey, function () use ($moduleKey, $editionId) {
            $fields = IsoCatalogField::query()
                ->where('status', 'active')
                ->where(function ($q) use ($moduleKey) { $q->where('module_key', $moduleKey)->orWhere('module_key', 'ALL'); })
                ->with(['validationRules', 'dependencies', 'lookup.activeValues', 'fieldGroup'])
                ->orderBy('display_order')->orderBy('technical_key')->get();

            return $fields->all();
        }, 3600);
    }

    /** @return array<string, mixed>|null */
    public function jsonSchemaFor(IsoCatalogField $field): ?array
    {
        if (!Schema::hasTable('iso_catalog_json_schemas')) return null;
        $raw = DB::table('iso_catalog_json_schemas')->where('field_id', $field->id)->where('status', 'active')->value('schema');
        if ($raw === null) return null;
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        return is_array($decoded) ? $decoded : null;
    }

    /** @return array<int, array{value:string,label:string}> */
    public function relationOptions(IsoCatalogField $field): array
    {
        $target = $field->relation_target ?: str_replace('relation:', '', (string) $field->data_type);
        return match ($target) {
            'users' => $this->userOptions(),
            'departments' => $this->tableOptions('departments', ['name', 'title', 'caption']),
            'processes' => $this->tableOptions('processes', ['name', 'title', 'caption']),
            default => [],
        };
    }

    /** @return array<int, array{value:string,label:string}> */
    private function userOptions(): array
    {
        if (!Schema::hasTable('users')) return [];
        $nameColumn = Schema::hasColumn('users', 'full_name') ? 'full_name' : 'name';
        $query = DB::table('users')->select('id', $nameColumn . ' as label')->orderBy($nameColumn);
        if (Schema::hasColumn('users', 'status')) $query->where('status', 'active');
        if (Schema::hasColumn('users', 'deleted_at')) $query->whereNull('deleted_at');
        return $query->get()->map(fn ($row) => ['value' => (string) $row->id, 'label' => (string) ($row->label ?: $row->id)])->all();
    }

    /** @return array<int, array{value:string,label:string}> */
    private function tableOptions(string $table, array $nameColumns): array
    {
        $resolver = app(ReferenceTableResolver::class);
        $schema = $resolver->schema($table);
        if (!$schema->hasTable($table)) return [];
        $nameColumn = collect($nameColumns)->first(fn ($column) => $schema->hasColumn($table, $column)) ?? 'id';
        $query = $resolver->table($table)->select('id', $nameColumn . ' as label')->orderBy($nameColumn);
        if ($schema->hasColumn($table, 'is_active')) $query->where('is_active', true);
        if ($schema->hasColumn($table, 'soft_delete')) {
            $query->where(fn ($q) => $q->where('soft_delete', 0)->orWhereNull('soft_delete'));
        } elseif ($schema->hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        return $query->get()->map(fn ($row) => ['value' => (string) $row->id, 'label' => (string) ($row->label ?: $row->id)])->all();
    }
}

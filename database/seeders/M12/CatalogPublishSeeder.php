<?php

namespace Database\Seeders\M12;

use App\Models\FlinkISO\IsoAuditLog;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogVersion;
use App\Services\IsoCatalog\CatalogCache;
use Illuminate\Support\Facades\DB;

/**
 * Publishes an immutable per-standard catalog version with release label
 * 1.0.0. The snapshot contains every catalog table (not just fields) and a
 * sha256 checksum. Re-runs are no-ops once a published version exists; the
 * ImmutableOncePublished trait would otherwise reject edits.
 */
class CatalogPublishSeeder extends M12Seeder
{
    public const RELEASE_VERSION = '1.0.0';
    public const DIRECTION = 'ltr';

    /** catalog table => JSON columns decoded in the snapshot */
    private const TABLES = [
        'iso_catalog_standards' => [],
        'iso_catalog_editions' => [],
        'iso_catalog_clauses' => ['title'],
        'iso_catalog_clause_equivalences' => ['notes'],
        'iso_catalog_modules' => ['name', 'description'],
        'iso_catalog_field_groups' => ['name'],
        'iso_catalog_lookup_sets' => [],
        'iso_catalog_lookups' => ['label_key'],
        'iso_catalog_lookup_values' => ['label_key'],
        'iso_catalog_validation_rules' => ['parameters'],
        'iso_catalog_json_schemas' => ['schema'],
        'iso_catalog_fields' => ['validation_parameters', 'locale_coverage', 'reporting_meta'],
        'iso_catalog_field_editions' => [],
        'iso_catalog_field_clauses' => [],
        'iso_catalog_field_rules' => ['parameters'],
        'iso_catalog_field_validation_rules' => ['parameters'],
        'iso_catalog_field_dependencies' => ['parameters'],
        'iso_catalog_dependencies' => ['parameters'],
        'iso_catalog_mappings' => [],
        'iso_catalog_mapping_clauses' => [],
    ];

    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;

            foreach (IsoCatalogStandard::where('is_active', true)->orderBy('code')->get() as $standard) {
                $existing = IsoCatalogVersion::where('standard_id', $standard->id)
                    ->where('version_no', 1)->where('status', 'published')->first();
                if ($existing) { $this->activateFields($standard->code, $existing->id); $updated++; continue; }

                $versionNo = (int) IsoCatalogVersion::where('standard_id', $standard->id)->max('version_no') + 1;
                if ($versionNo < 1) $versionNo = 1;
                if ($versionNo !== 1 && IsoCatalogVersion::where('standard_id', $standard->id)->where('status', 'published')->exists()) {
                    // A per-standard catalog version already exists; nothing to publish additively here.
                    $updated++;
                    continue;
                }

                $version = IsoCatalogVersion::firstOrCreate(
                    ['standard_id' => $standard->id, 'version_no' => $versionNo],
                    ['status' => 'draft', 'snapshot' => [], 'content_hash' => null]
                );

                $this->activateFields($standard->code, $version->id);

                $snapshot = $this->snapshot($standard, $versionNo, $version->id);
                $hash = hash('sha256', self::canonicalJson($snapshot));

                $version->fill([
                    'status' => 'published',
                    'snapshot' => $snapshot,
                    'content_hash' => $hash,
                    'published_at' => now(),
                    'published_by' => null,
                    'confirmed_by' => null,
                    'created_by' => null,
                ])->save();

                IsoAuditLog::create([
                    'organisation_id' => null, 'actor_id' => null, 'event' => 'catalog.version.published',
                    'auditable_type' => IsoCatalogVersion::class, 'auditable_id' => $version->id,
                    'before_state' => ['status' => 'draft'],
                    'after_state' => ['version_id' => $version->id, 'release_version' => self::RELEASE_VERSION, 'content_hash' => $hash],
                    'reason' => 'M12.2 catalog seeding release ' . self::RELEASE_VERSION, 'ip' => null, 'created_at' => now(),
                ]);

                $created++;
            }

            app(CatalogCache::class)->bump();
            $this->report('published_versions', $created, $updated);
        });
    }

    /** @return array<string, mixed> */
    public function snapshot(IsoCatalogStandard $standard, int $versionNo, ?int $versionId = null): array
    {
        $tables = [];
        foreach (self::TABLES as $table => $jsonColumns) $tables[$table] = $this->readTable($table, $jsonColumns);

        return [
            'release_version' => self::RELEASE_VERSION,
            'direction' => self::DIRECTION,
            'version_no' => $versionNo,
            'version_id' => $versionId,
            'standard_code' => $standard->code,
            'standard' => ['id' => $standard->id, 'code' => $standard->code, 'title' => $standard->title, 'is_active' => (bool) $standard->is_active],
            'tables' => $tables,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function readTable(string $table, array $jsonColumns): array
    {
        $orderColumn = 'id';
        if ($table === 'iso_catalog_field_editions') $orderColumn = 'field_id';
        if ($table === 'iso_catalog_field_clauses') $orderColumn = 'field_id';
        if ($table === 'iso_catalog_field_validation_rules') $orderColumn = 'field_id';
        if ($table === 'iso_catalog_mapping_clauses') $orderColumn = 'mapping_id';

        $query = DB::table($table)->orderBy($orderColumn);
        if (in_array($table, ['iso_catalog_field_editions', 'iso_catalog_field_clauses', 'iso_catalog_field_validation_rules', 'iso_catalog_mapping_clauses'], true)) {
            $query->orderBy($table === 'iso_catalog_field_editions' ? 'edition_id' : ($table === 'iso_catalog_field_clauses' ? 'clause_id' : ($table === 'iso_catalog_field_validation_rules' ? 'validation_rule_id' : 'clause_id')));
        }
        $rows = $query->get()->map(fn ($row) => (array) $row)->all();
        foreach ($rows as &$row) {
            foreach ($jsonColumns as $column) {
                if (isset($row[$column]) && is_string($row[$column])) $row[$column] = json_decode($row[$column], true);
            }
        }
        unset($row);
        return $rows;
    }

    private function activateFields(string $standardCode, int $versionId): void
    {
        DB::table('iso_catalog_fields')
            ->where(function ($q) use ($standardCode) { $q->where('standard_code', $standardCode)->orWhere('module_key', 'ALL'); })
            ->update(['status' => 'active', 'introduced_in_version_id' => $versionId, 'updated_at' => now()]);
    }
}

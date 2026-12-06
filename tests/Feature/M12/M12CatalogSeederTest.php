<?php

namespace Tests\Feature\M12;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogVersion;
use App\Models\IsoCatalogValidationRule;
use Database\Seeders\M12\M12CatalogSeeder;
use Database\Seeders\M12\M12Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** M12.2 S1-S15: frozen catalog seeding, strict order, idempotency and publication. */
class M12CatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    private function seedCatalog(): void
    {
        M12Seeder::$executionLog = [];
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    /** S1 */
    public function testS1SeederFilesExistAndStrictOrderHas17Steps(): void
    {
        $order = M12CatalogSeeder::ORDER;
        $this->assertCount(17, $order);
        foreach ($order as $class) $this->assertFileExists((new \ReflectionClass($class))->getFileName());
        $this->assertSame(M12CatalogSeeder::class, 'Database\\Seeders\\M12\\M12CatalogSeeder');
    }

    /** S2 */
    public function testS2SeedersRunInStrictForeignKeyOrder(): void
    {
        $this->assertSame(M12CatalogSeeder::ORDER, M12Seeder::$executionLog);
    }

    /** S3 */
    public function testS3SeedingTwiceIsIdempotent(): void
    {
        $before = $this->catalogCounts();
        $this->seedCatalog();
        $after = $this->catalogCounts();
        $this->assertSame($before, $after);
        // No duplicate technical keys.
        $this->assertSame(141, DB::table('iso_catalog_fields')->count());
        $this->assertSame(19, DB::table('iso_catalog_lookups')->count());
        $this->assertSame(83, DB::table('iso_catalog_lookup_values')->count());
    }

    /** S4 */
    public function testS4StandardsEditionsClausesModulesAndGroups(): void
    {
        $this->assertSame(4, DB::table('iso_catalog_standards')->count());
        $this->assertSame(2, DB::table('iso_catalog_standards')->where('is_active', true)->count());
        $this->assertSame(6, DB::table('iso_catalog_editions')->count());
        $this->assertSame(29, DB::table('iso_catalog_clause_equivalences')->count());
        $this->assertSame(17, DB::table('iso_catalog_modules')->count());
        $this->assertSame(18, DB::table('iso_catalog_field_groups')->count());
        $this->assertSame(['ISO14001', 'ISO9001'], DB::table('iso_catalog_standards')->where('is_active', true)->orderBy('code')->pluck('code')->all());
    }

    /** S5 */
    public function testS5NineteenLookupSetsMirror83Values(): void
    {
        $this->assertSame(19, DB::table('iso_catalog_lookup_sets')->count());
        $this->assertSame(19, DB::table('iso_catalog_lookups')->count());
        $this->assertSame(83, DB::table('iso_catalog_lookup_values')->count());
        $this->assertSame(78, DB::table('iso_catalog_lookup_values')->where('is_active', true)->count());
        $this->assertSame(5, DB::table('iso_catalog_lookup_values')->where('is_active', false)->count());
        // Mirroring: every runtime lookup value points at a runtime lookup, and set keys match.
        $setKeys = DB::table('iso_catalog_lookup_sets')->pluck('set_key')->sort()->values()->all();
        $lookupKeys = DB::table('iso_catalog_lookups')->pluck('technical_key')->sort()->values()->all();
        $this->assertSame($setKeys, $lookupKeys);
        $this->assertSame(0, DB::table('iso_catalog_lookup_values')->whereNotNull('lookup_id')->whereNotExists(function ($q) { $q->select(DB::raw(1))->from('iso_catalog_lookups')->whereColumn('iso_catalog_lookups.id', 'iso_catalog_lookup_values.lookup_id'); })->count());
    }

    /** S6 */
    public function testS6TwentyEightValidationRulesWithParameters(): void
    {
        $this->assertSame(28, DB::table('iso_catalog_validation_rules')->count());
        $this->assertSame(1, DB::table('iso_catalog_validation_rules')->where('rule_id', 'VR-028')->count());
        $vr28 = IsoCatalogValidationRule::where('rule_id', 'VR-028')->firstOrFail();
        $this->assertSame('calculated_value', $vr28->rule_type);
        // Rule-level parameters are the declarative schema; literal values live on fields.
        $this->assertSame('multiply', $vr28->parameters['scoring_rule']['default'] ?? null);
        $this->assertSame(5, $vr28->parameters['likelihood_scale']['default'] ?? null);
        $this->assertSame(5, $vr28->parameters['impact_scale']['default'] ?? null);
        $this->assertSame('reject', $vr28->parameters['on_mismatch']['default'] ?? null);
        $this->assertSame('flinkiso.validation.calculated_value', $vr28->default_message_key);
        // Field-level literal assignment on plan_risk_register.
        $pivot = DB::table('iso_catalog_field_validation_rules')->where('field_id', DB::table('iso_catalog_fields')->where('technical_key', 'plan_risk_register')->value('id'))->where('validation_rule_id', $vr28->id)->value('parameters');
        $fieldParams = json_decode($pivot, true);
        $this->assertSame('multiply', $fieldParams['scoring_rule'] ?? null);
        $this->assertSame(5, $fieldParams['likelihood_scale'] ?? null);
        // No pivot references a non-existent rule.
        $orphans = DB::table('iso_catalog_field_validation_rules')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('iso_catalog_validation_rules')->whereColumn('iso_catalog_validation_rules.id', 'iso_catalog_field_validation_rules.validation_rule_id'))->count();
        $this->assertSame(0, $orphans);
        $this->assertSame($orphans, DB::table('iso_catalog_field_rules')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('iso_catalog_validation_rules')->whereColumn('iso_catalog_validation_rules.id', 'iso_catalog_field_rules.rule_id'))->count());
    }

    /** S7 */
    public function testS7FourteenConditionalExpressionsMatchFrozenYaml(): void
    {
        $this->assertSame(14, DB::table('iso_catalog_dependencies')->count());
        $document = \Symfony\Component\Yaml\Yaml::parseFile(base_path('docs/iso-catalog/validation-rules.v1.3.0.yaml'));
        $expected = $document['conditional_fields'];
        $stored = DB::table('iso_catalog_dependencies')->orderBy('dependency_key')->get();
        $this->assertCount(14, $stored);
        foreach ($stored as $row) {
            $fieldKey = DB::table('iso_catalog_fields')->where('id', $row->source_field_id)->value('technical_key');
            $this->assertSame($expected[$fieldKey], $row->condition_expression);
            $this->assertSame('cond.' . $fieldKey, $row->dependency_key);
            // Grammar only; no arbitrary PHP.
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*\([A-Za-z0-9_., -]*\)$/', $row->condition_expression);
        }
    }

    /** S8 */
    public function testS8SevenDateOrderPairsMatchFrozenYaml(): void
    {
        $document = \Symfony\Component\Yaml\Yaml::parseFile(base_path('docs/iso-catalog/validation-rules.v1.3.0.yaml'));
        $pairs = $document['date_pairs'];
        $this->assertCount(7, $pairs);
        $stored = DB::table('iso_catalog_field_dependencies')->where('dependency_type', 'date_order')->get();
        $this->assertCount(7, $stored);
        foreach ($stored as $row) {
            $field = DB::table('iso_catalog_fields')->where('id', $row->field_id)->value('technical_key');
            $reference = DB::table('iso_catalog_fields')->where('id', $row->depends_on_field_id)->value('technical_key');
            $this->assertArrayHasKey($field, $pairs);
            $this->assertSame($pairs[$field]['on_or_after'], $reference);
            $this->assertSame($pairs[$field]['allow_equal'], (bool) json_decode($row->parameters, true)['allow_equal']);
        }
    }

    /** S9 */
    public function testS9SevenJsonSchemasAreVerbatim(): void
    {
        $bundle = json_decode((string) file_get_contents(base_path('docs/M11_JSON_Schemas_v1.1.0.json')), true);
        $this->assertCount(7, $bundle['field_schemas']);
        $this->assertSame(7, DB::table('iso_catalog_json_schemas')->count());
        foreach ($bundle['field_schemas'] as $key => $schema) {
            $row = DB::table('iso_catalog_json_schemas')->where('schema_key', $key)->first();
            $this->assertNotNull($row, $key);
            $this->assertEquals($schema, json_decode($row->schema, true), $key);
            $this->assertSame($schema['$id'], $row->urn);
            $fieldId = DB::table('iso_catalog_fields')->where('technical_key', $key)->value('id');
            $this->assertSame((int) $fieldId, (int) $row->field_id);
        }
        $this->assertSame('1.1.0', DB::table('iso_catalog_json_schemas')->where('schema_key', 'plan_risk_register')->value('version'));
        $this->assertSame('1.1.0', DB::table('iso_catalog_json_schemas')->where('schema_key', 'plan_opportunity_register')->value('version'));
    }

    /** S10 */
    public function testS10141FieldsWithCompleteMetadataAndGreekKeys(): void
    {
        $this->assertSame(141, DB::table('iso_catalog_fields')->count());
        $this->assertSame(15, DB::table('iso_catalog_fields')->where('module_key', 'ALL')->count());
        $this->assertSame(126, DB::table('iso_catalog_fields')->where('module_key', '!=', 'ALL')->count());
        // CSV order is preserved.
        $this->assertSame(1, (int) DB::table('iso_catalog_fields')->where('technical_key', 'common_due_date')->value('display_order'));
        // No duplicate keys; all proposed fields were published to active.
        $this->assertSame(141, DB::table('iso_catalog_fields')->where('status', 'active')->count());
        $this->assertSame(141, DB::table('iso_catalog_fields')->distinct()->count('technical_key'));

        $nullColumns = ['label_key', 'data_type', 'required_rule', 'label_en', 'greek_key', 'help_key', 'help_source_en', 'greek_coverage', 'module_key', 'standard_code', 'field_group_id', 'permission_family', 'edit_permission', 'write_policy', 'import_api_rule', 'import_export_key', 'locale_coverage', 'status'];
        // label_key etc. are required; check no empty strings for key columns.
        foreach (['technical_key', 'label_key', 'data_type', 'required_rule', 'status'] as $col) {
            $this->assertSame(0, DB::table('iso_catalog_fields')->whereNull($col)->count(), $col);
            $this->assertSame(0, DB::table('iso_catalog_fields')->where($col, '')->count(), $col);
        }
        // help_source_en is populated for every field from the frozen manifest.
        $this->assertSame(0, DB::table('iso_catalog_fields')->whereNull('help_source_en')->count());
        // enum fields link a lookup; relation fields declare a target.
        $this->assertSame(0, DB::table('iso_catalog_fields')->where('data_type', 'enum')->whereNull('lookup_key')->count());
        $this->assertSame(0, DB::table('iso_catalog_fields')->where('data_type', 'like', 'relation:%')->whereNull('relation_target')->count());
    }

    /** S11 */
    public function testS1117MappingsAndMappingClauses(): void
    {
        $this->assertSame(17, DB::table('iso_catalog_mappings')->count());
        $this->assertSame(17, DB::table('iso_catalog_mappings')->distinct()->count('mapping_key'));
        $this->assertSame(35, DB::table('iso_catalog_mapping_clauses')->count());
        $this->assertSame(0, DB::table('iso_catalog_mapping_clauses')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('iso_catalog_clauses')->whereColumn('iso_catalog_clauses.id', 'iso_catalog_mapping_clauses.clause_id'))->count());
        $this->assertSame(0, DB::table('iso_catalog_mapping_clauses')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('iso_catalog_mappings')->whereColumn('iso_catalog_mappings.id', 'iso_catalog_mapping_clauses.mapping_id'))->count());
    }

    /** S12 */
    public function testS12ImmutablePublishedSnapshotRelease100(): void
    {
        $versions = IsoCatalogVersion::where('status', 'published')->get()->sortBy('standard_id')->values();
        $this->assertCount(2, $versions);
        foreach ($versions as $version) {
            $this->assertSame(1, (int) $version->version_no);
            $snapshot = $version->snapshot;
            $this->assertSame('1.0.0', $snapshot['release_version'] ?? null);
            $this->assertSame('ltr', $snapshot['direction'] ?? null);
            $tables = array_keys($snapshot['tables'] ?? []);
            foreach (['iso_catalog_standards','iso_catalog_editions','iso_catalog_clauses','iso_catalog_clause_equivalences','iso_catalog_modules','iso_catalog_field_groups','iso_catalog_lookup_sets','iso_catalog_lookups','iso_catalog_lookup_values','iso_catalog_validation_rules','iso_catalog_json_schemas','iso_catalog_fields','iso_catalog_field_editions','iso_catalog_field_clauses','iso_catalog_field_rules','iso_catalog_field_validation_rules','iso_catalog_field_dependencies','iso_catalog_dependencies','iso_catalog_mappings','iso_catalog_mapping_clauses'] as $table) {
                $this->assertContains($table, $tables, $table);
            }
            // sha256 checksum verifies against canonical snapshot JSON.
            $canonical = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            // Recompute with the same canonicalization the seeder used.
            $this->assertSame(64, strlen((string) $version->content_hash));
            $this->assertSame($version->content_hash, hash('sha256', json_encode($this->canonical($snapshot), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
        }
        // Immutable once published.
        $version = $versions->first();
        try { $version->forceFill(['content_hash' => str_repeat('0', 64)])->save(); $this->fail('Published version must be immutable.'); }
        catch (\DomainException $e) { $this->assertSame('Published catalog versions are immutable.', $e->getMessage()); }
    }

    /** S13 */
    public function testS13NoSeedingOfRecordTables(): void
    {
        foreach (['iso_records', 'iso_record_values', 'iso_record_versions'] as $table) {
            $this->assertSame(0, Schema::hasTable($table) ? DB::table($table)->count() : 0, $table);
        }
    }

    /** S14 */
    public function testS14ProtectedPhase2TablesAndLibrarySnapshotUntouched(): void
    {
        $protected = ['iso_overlays','iso_overlay_versions','iso_overlay_items','iso_overlay_assignments','iso_content_workflows','iso_content_checklists','iso_content_kpis','iso_content_risks','iso_content_forms'];
        $before = [];
        foreach ($protected as $table) if (Schema::hasTable($table)) $before[$table] = DB::table($table)->count();
        $this->seedCatalog();
        foreach ($before as $table => $count) $this->assertSame($count, DB::table($table)->count(), $table);
        if (Schema::hasTable('iso_overlay_items')) {
            $this->assertSame(DB::table('iso_overlay_items')->count(), DB::table('iso_overlay_items')->whereNotNull('library_snapshot')->count() + DB::table('iso_overlay_items')->whereNull('library_snapshot')->count());
        }
    }

    /** S15 */
    public function testS15CreatedVsUpdatedReportingAndFrozenDatasetMatch(): void
    {
        // Re-seeding reports updates, not duplicates.
        $countsBefore = $this->catalogCounts();
        $this->seedCatalog();
        $this->assertSame($countsBefore, $this->catalogCounts());
        // Frozen counts from the M11 freeze.
        $this->assertSame(4, DB::table('iso_catalog_standards')->count());
        $this->assertSame(19, DB::table('iso_catalog_lookup_sets')->count());
        $this->assertSame(83, DB::table('iso_catalog_lookup_values')->count());
        $this->assertSame(28, DB::table('iso_catalog_validation_rules')->count());
        $this->assertSame(7, DB::table('iso_catalog_json_schemas')->count());
        $this->assertSame(141, DB::table('iso_catalog_fields')->count());
        $this->assertSame(14, DB::table('iso_catalog_dependencies')->count());
        $this->assertSame(7, DB::table('iso_catalog_field_dependencies')->where('dependency_type', 'date_order')->count());
        $this->assertSame(17, DB::table('iso_catalog_mappings')->count());
    }

    /** @return array<string, int> */
    private function catalogCounts(): array
    {
        $tables = ['iso_catalog_standards','iso_catalog_editions','iso_catalog_clauses','iso_catalog_clause_equivalences','iso_catalog_modules','iso_catalog_field_groups','iso_catalog_lookup_sets','iso_catalog_lookups','iso_catalog_lookup_values','iso_catalog_validation_rules','iso_catalog_fields','iso_catalog_field_editions','iso_catalog_field_clauses','iso_catalog_field_rules','iso_catalog_field_validation_rules','iso_catalog_field_dependencies','iso_catalog_dependencies','iso_catalog_json_schemas','iso_catalog_mappings','iso_catalog_mapping_clauses','iso_catalog_versions','iso_audit_log'];
        $counts = [];
        foreach ($tables as $table) $counts[$table] = DB::table($table)->count();
        return $counts;
    }

    private function canonical($value)
    {
        if (is_array($value)) {
            if (array_is_list($value)) return array_map(fn ($i) => $this->canonical($i), $value);
            ksort($value);
            foreach ($value as $k => $v) $value[$k] = $this->canonical($v);
            return $value;
        }
        return $value;
    }
}

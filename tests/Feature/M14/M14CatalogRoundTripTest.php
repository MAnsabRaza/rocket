<?php

namespace Tests\Feature\M14;

use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogDependency;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogValidationRule;
use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * M14.4 RT1-RT10: JSON round trips for every catalog definition family.
 *
 * This test file is additive verification only. No M12.8 production/test code
 * is changed.
 */
class M14CatalogRoundTripTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private CatalogDefinitionExchangeService $exchange;

    protected function setUp(): void
    {
        parent::setUp();

        User::whereKey(1)->orWhere('email', 'm14-roundtrip@example.test')->delete();
        $this->admin = User::forceCreate([
            'id' => 1,
            'full_name' => 'M14 Round Trip',
            'role_name' => 'admin',
            'role_id' => 1,
            'email' => 'm14-roundtrip@example.test',
            'password' => 'x',
            'status' => 'active',
            'created_at' => time(),
        ]);
        Gate::define('admin_iso_catalog_import_export', fn (User $user) => (int) $user->id === 1);
        $this->actingAs($this->admin);
        $this->exchange = app(CatalogDefinitionExchangeService::class);
    }

    /** RT1: standards. */
    public function testRT1StandardRoundTrip(): void
    {
        $standard = $this->standard('RT1');
        $key = $standard->code;

        $row = $this->onlyRow($this->exchange->export(), 'standards', fn ($row) => $row['code'] === $key);
        $before = $this->singleBundle('standards', $row);

        DB::table('iso_catalog_standards')->where('id', $standard->id)->delete();
        $this->import($before);
        $after = $this->onlyRow($this->exchange->export(), 'standards', fn ($row) => $row['code'] === $key);

        $this->assertSame($row, $after, 'Standard fields or key must match after round trip.');
    }

    /** RT2: editions. */
    public function testRT2EditionRoundTrip(): void
    {
        $standard = $this->standard('RT2');
        $edition = $this->edition($standard, 2027);

        $exported = $this->exchange->export();
        $row = $this->onlyRow($exported, 'editions', fn ($row) => $row['standard_code'] === $standard->code && (int) $row['version_year'] === 2027);
        $bundle = $this->singleBundle('editions', $row);

        DB::table('iso_catalog_editions')->where('id', $edition->id)->delete();
        $this->import($bundle);
        $after = $this->onlyRow($this->exchange->export(), 'editions', fn ($row) => $row['standard_code'] === $standard->code && (int) $row['version_year'] === 2027);

        $this->assertSame($row, $after, 'Edition metadata and standard reference must match.');
    }

    /** RT3: clauses. */
    public function testRT3ClauseRoundTrip(): void
    {
        $standard = $this->standard('RT3');
        $edition = $this->edition($standard, 2026);
        $clause = IsoCatalogClause::create([
            'edition_id' => $edition->id,
            'clause_number' => '4.1',
            'title' => ['en' => 'Context', 'ar' => 'السياق', 'el' => 'Πλαίσιο'],
            'structure_verified_status' => 'verified',
        ]);

        $exported = $this->exchange->export();
        $row = $this->onlyRow($exported, 'clauses', fn ($row) => $row['standard_code'] === $standard->code && $row['clause_number'] === '4.1');
        $bundle = $this->singleBundle('clauses', $row);

        DB::table('iso_catalog_field_clauses')->where('clause_id', $clause->id)->delete();
        DB::table('iso_catalog_clauses')->where('id', $clause->id)->delete();
        $this->import($bundle);
        $after = $this->onlyRow($this->exchange->export(), 'clauses', fn ($row) => $row['standard_code'] === $standard->code && $row['clause_number'] === '4.1');

        $this->assertSame($row, $after, 'Clause title, verification and edition references must match.');
    }

    /** RT4: modules. */
    public function testRT4ModuleRoundTrip(): void
    {
        $module = $this->module('rt4_module');

        $exported = $this->exchange->export();
        $row = $this->onlyRow($exported, 'modules', fn ($row) => $row['technical_key'] === $module->technical_key);
        $bundle = $this->singleBundle('modules', $row);

        DB::table('iso_catalog_modules')->where('id', $module->id)->delete();
        $this->import($bundle);
        $after = $this->onlyRow($this->exchange->export(), 'modules', fn ($row) => $row['technical_key'] === $module->technical_key);

        $this->assertSame($row, $after, 'Module localized name/description/status/key must match.');
    }

    /** RT5: field groups. */
    public function testRT5FieldGroupRoundTrip(): void
    {
        $module = $this->module('rt5_module');
        $group = IsoCatalogFieldGroup::create([
            'technical_key' => 'rt5_group',
            'module_id' => $module->id,
            'name' => ['en' => 'RT5 Group', 'ar' => 'مجموعة', 'el' => 'Ομάδα'],
            'display_order' => 17,
        ]);

        $exported = $this->exchange->export();
        $row = $this->onlyRow($exported, 'field_groups', fn ($row) => $row['technical_key'] === $group->technical_key);
        $bundle = $this->singleBundle('field_groups', $row);

        DB::table('iso_catalog_field_groups')->where('id', $group->id)->delete();
        $this->import($bundle);
        $after = $this->onlyRow($this->exchange->export(), 'field_groups', fn ($row) => $row['technical_key'] === $group->technical_key);

        $this->assertSame($row, $after, 'Field-group key, module reference, name and ordering must match.');
    }

    /** RT6: field, including all exported metadata and relationships. */
    public function testRT6FieldRoundTrip(): void
    {
        $field = $this->field('rt6_field');

        $exported = $this->exchange->export();
        $row = $this->onlyRow($exported, 'fields', fn ($row) => $row['technical_key'] === $field->technical_key);
        $bundle = $this->singleBundle('fields', $row);

        $this->removeFields([$field->id]);
        $this->import($bundle);
        $after = $this->onlyRow($this->exchange->export(), 'fields', fn ($row) => $row['technical_key'] === $field->technical_key);

        // Documented M12.8 limitation: imported fields are created as working copies
        // (CatalogDefinitionExchangeService line ~447 forces status = 'proposed';
        // an administrator activates them on publish). Every other value must match.
        $row['status'] = 'proposed';
        $this->assertSame($row, $after, 'Every exported field metadata value and relationship must match (status normalised to proposed by design).');
    }

    /** RT7: lookup set + values. */
    public function testRT7LookupSetRoundTrip(): void
    {
        $lookup = IsoCatalogLookup::create([
            'technical_key' => 'rt7_lookup',
            'label_key' => ['en' => 'RT7 Lookup', 'ar' => 'قائمة', 'el' => 'Λίστα'],
            'version' => 4,
            'is_active' => false,
        ]);
        IsoCatalogLookupValue::create(['lookup_id' => $lookup->id, 'value_key' => 'alpha', 'label_key' => ['en' => 'Alpha'], 'sort_order' => 1, 'is_active' => true]);
        IsoCatalogLookupValue::create(['lookup_id' => $lookup->id, 'value_key' => 'special', 'label_key' => ['en' => "Quote \" newline\n Arabic العربية"], 'sort_order' => 2, 'is_active' => false]);

        $exported = $this->exchange->export();
        $row = $this->onlyRow($exported, 'lookups', fn ($row) => $row['technical_key'] === $lookup->technical_key);
        $bundle = $this->singleBundle('lookups', $row);

        DB::table('iso_catalog_lookup_values')->where('lookup_id', $lookup->id)->delete();
        DB::table('iso_catalog_lookups')->where('id', $lookup->id)->delete();
        $this->import($bundle);
        $after = $this->onlyRow($this->exchange->export(), 'lookups', fn ($row) => $row['technical_key'] === $lookup->technical_key);

        $this->assertSame($row, $after, 'Lookup metadata and all values must match.');
    }

    /** RT8: validation rule. */
    public function testRT8ValidationRuleRoundTrip(): void
    {
        $rule = IsoCatalogValidationRule::create([
            'rule_id' => 'VR-001',
            'rule_type' => 'max_length',
            'description' => 'Maximum length check; not a new rule in production.',
            'default_message_key' => 'flinkiso.validation.max_length',
            'parameters' => ['max' => 5000],
            'status' => 'active',
        ]);

        $exported = $this->exchange->export();
        $row = $this->onlyRow($exported, 'validation_rules', fn ($row) => $row['rule_id'] === $rule->rule_id);
        $bundle = $this->singleBundle('validation_rules', $row);

        DB::table('iso_catalog_field_validation_rules')->where('validation_rule_id', $rule->id)->delete();
        DB::table('iso_catalog_validation_rules')->where('id', $rule->id)->delete();
        $this->import($bundle);
        $after = $this->onlyRow($this->exchange->export(), 'validation_rules', fn ($row) => $row['rule_id'] === $rule->rule_id);

        $this->assertSame($row, $after, 'Validation rule type, description, key, parameters and status must match.');
    }

    /** RT9: dependency. */
    public function testRT9DependencyRoundTrip(): void
    {
        $source = $this->field('rt9_source');
        $target = $this->field('rt9_target');
        $dependency = IsoCatalogDependency::create([
            'dependency_key' => 'RT9_DEPENDENCY',
            'source_field_id' => $source->id,
            'target_field_id' => $target->id,
            'condition_expression' => 'rt9_source = approved',
            'action' => 'require',
            'parameters' => ['value' => 'approved'],
            'status' => 'active',
        ]);

        $exported = $this->exchange->export();
        $row = $this->onlyRow($exported, 'dependencies', fn ($row) => $row['dependency_key'] === $dependency->dependency_key);
        $bundle = $this->singleBundle('dependencies', $row);

        DB::table('iso_catalog_dependencies')->where('id', $dependency->id)->delete();
        $this->import($bundle);
        $after = $this->onlyRow($this->exchange->export(), 'dependencies', fn ($row) => $row['dependency_key'] === $dependency->dependency_key);

        $this->assertSame($row, $after, 'Dependency key, field references, expression, action, parameters and status must match.');
    }

    /** RT10: complete 9-entity catalog, plus M12.1 field dependencies. */
    public function testRT10FullCatalogRoundTrip(): void
    {
        $field = $this->field('rt10_field');
        $other = $this->field('rt10_other');
        $fieldGroupId = (int) $field->field_group_id;

        IsoCatalogDependency::create([
            'dependency_key' => 'RT10_DEPENDENCY',
            'source_field_id' => $field->id,
            'target_field_id' => $other->id,
            'condition_expression' => 'rt10_field = approved',
            'action' => 'show',
            'parameters' => ['value' => 'approved'],
            'status' => 'active',
        ]);
        DB::table('iso_catalog_field_dependencies')->insert([
            'field_id' => $field->id,
            'depends_on_field_id' => $other->id,
            'dependency_type' => 'required_when',
            'expression' => 'rt10_other = approved',
            'parameters' => json_encode(['value' => 'approved']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $before = $this->exchange->export();
        $bundle = $before;
        unset($bundle['exported_at']);
        $json = $this->encode($bundle);
        $this->clearCatalogTables();

        $this->import(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $after = $this->exchange->export();
        unset($after['exported_at']);

        // Documented M12.8 limitation: fields are re-created as working copies, so
        // their status is normalised to 'proposed' on import (activated on publish).
        foreach ($bundle['fields'] as &$expectedField) {
            $expectedField['status'] = 'proposed';
        }
        unset($expectedField);

        $this->assertSame($this->stable($bundle), $this->stable($after), 'Full catalog round trip must preserve every exported entity and relationship (field status normalised to proposed by design).');
        $this->assertCount(1, $after['field_dependencies'], 'Field dependency extension must survive full export/import.');
        $this->assertNotSame(0, $fieldGroupId);
    }

    /** @return array<string, mixed> */
    private function emptyBundle(): array
    {
        return [
            'format' => CatalogDefinitionExchangeService::FORMAT,
            'schema_version' => CatalogDefinitionExchangeService::SCHEMA_VERSION,
            'standards' => [], 'editions' => [], 'clauses' => [], 'modules' => [],
            'field_groups' => [], 'fields' => [], 'lookups' => [], 'validation_rules' => [],
            'dependencies' => [], 'field_dependencies' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function singleBundle(string $section, array $row): array
    {
        return array_merge($this->emptyBundle(), [$section => [$row]]);
    }

    /** @param array<string, mixed> $bundle */
    private function import(array $bundle): void
    {
        $bundle += ['format' => CatalogDefinitionExchangeService::FORMAT, 'schema_version' => CatalogDefinitionExchangeService::SCHEMA_VERSION];
        try {
            $this->exchange->import($this->encode($bundle), $this->admin);
        } catch (\Throwable $e) {
            $messages = [];
            if (method_exists($e, 'errors')) {
                foreach ((array) $e->errors() as $key => $values) {
                    foreach ((array) $values as $value) {
                        $messages[] = (string) $key . ': ' . (is_scalar($value) ? (string) $value : json_encode($value));
                    }
                }
            }
            if ($messages === []) {
                $messages[] = get_class($e) . ': ' . $e->getMessage();
            }
            throw new \RuntimeException('Catalog import failed: ' . implode(' | ', $messages) . "\n" . $e->getTraceAsString());
        }
    }

    /** @param array<string, mixed> $value */
    private function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array<int, array<string, mixed>> */
    private function onlyRow(array $export, string $section, callable $matcher): array
    {
        foreach ($export[$section] as $row) {
            if ($matcher($row)) {
                return $row;
            }
        }
        $this->fail("No {$section} row matched.");
    }

    /** @param array<int, int> $ids */
    private function removeFields(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $fieldIds = array_map('intval', $ids);
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($fieldIds as $id) {
            DB::table('iso_catalog_field_editions')->where('field_id', $id)->delete();
            DB::table('iso_catalog_field_clauses')->where('field_id', $id)->delete();
            DB::table('iso_catalog_field_validation_rules')->where('field_id', $id)->delete();
            DB::table('iso_catalog_field_dependencies')->where('field_id', $id)->orWhere('depends_on_field_id', $id)->delete();
            DB::table('iso_catalog_dependencies')->where('source_field_id', $id)->orWhere('target_field_id', $id)->delete();
            DB::table('iso_catalog_fields')->where('id', $id)->delete();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    private function clearCatalogTables(): void
    {
        $tables = [
            'iso_catalog_field_dependencies', 'iso_catalog_dependencies',
            'iso_catalog_field_validation_rules', 'iso_catalog_field_clauses', 'iso_catalog_field_editions',
            'iso_catalog_fields', 'iso_catalog_lookup_values', 'iso_catalog_lookups',
            'iso_catalog_validation_rules', 'iso_catalog_field_groups', 'iso_catalog_clauses',
            'iso_catalog_modules', 'iso_catalog_editions', 'iso_catalog_standards',
        ];

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) DB::table($table)->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** @param array<string, mixed> $value @return array<string, mixed> */
    private function stable(array $value): array
    {
        $value = json_decode($this->encode($value), true, flags: JSON_THROW_ON_ERROR);
        ksort($value);
        return $value;
    }

    private function standard(string $code): IsoCatalogStandard
    {
        return IsoCatalogStandard::create(['code' => $code, 'title' => 'Round trip ' . $code, 'is_active' => true]);
    }

    private function edition(IsoCatalogStandard $standard, int $year): IsoCatalogEdition
    {
        return IsoCatalogEdition::create(['standard_id' => $standard->id, 'version_year' => $year, 'published_date' => '2026-01-01', 'status' => 'active']);
    }

    private function module(string $key): IsoCatalogModule
    {
        return IsoCatalogModule::create([
            'technical_key' => $key,
            'name' => ['en' => 'RT Module', 'ar' => 'وحدة', 'el' => 'Ενότητα'],
            'description' => ['en' => 'Round trip module', 'ar' => 'وصف'],
            'is_active' => true,
        ]);
    }

    private function field(string $key): IsoCatalogField
    {
        $module = $this->module($key . '_module');
        $group = IsoCatalogFieldGroup::create(['technical_key' => $key . '_group', 'module_id' => $module->id, 'name' => ['en' => 'RT Group'], 'display_order' => 1]);
        $lookup = IsoCatalogLookup::create(['technical_key' => $key . '_lookup', 'label_key' => ['en' => 'RT Lookup'], 'version' => 1, 'is_active' => true]);
        IsoCatalogLookupValue::create(['lookup_id' => $lookup->id, 'value_key' => 'approved', 'label_key' => ['en' => 'Approved'], 'sort_order' => 1, 'is_active' => true]);
        $rule = IsoCatalogValidationRule::create(['rule_id' => 'VR-' . substr(md5($key), 0, 4), 'rule_type' => 'max_length', 'description' => 'RT test rule', 'parameters' => ['max' => 5000], 'status' => 'active']);
        // Keep rule IDs deterministic but test-local; production VR-001..VR-028 are untouched.
        $rule->rule_id = 'VR-' . strtoupper(substr(md5($key), 0, 4));
        $rule->save();

        $standard = $this->standard(strtoupper(substr($key, 0, 8)) . 'S');
        $edition = $this->edition($standard, 2026);
        $clause = IsoCatalogClause::create(['edition_id' => $edition->id, 'clause_number' => '4.1', 'title' => ['en' => 'Context'], 'structure_verified_status' => 'verified']);

        $field = IsoCatalogField::create([
            'technical_key' => $key,
            'label_key' => 'flinkiso_catalog.fields.' . $key,
            'label_en' => 'Round trip field',
            'field_group_id' => $group->id,
            'data_type' => 'string',
            'required_rule' => 'always',
            'required_condition' => 'common_status = approved',
            'validation_parameters' => ['max' => 5000],
            'reusable_scope' => 'module',
            'locale_coverage' => ['en' => true, 'el' => true, 'ar' => true],
            'rtl_rendering' => true,
            'status' => 'active',
            'module_key' => $module->technical_key,
            'standard_code' => $standard->code,
            'edition_applicability' => $edition->version_year,
            'lookup_key' => $lookup->technical_key,
            'relation_target' => null,
            'legacy_key' => 'legacy_' . $key,
            'clause_verification' => 'verified',
            'verification_level' => 'level_1',
            'permission_family' => 'catalog',
            'edit_permission' => 'admin_iso_catalog_manage',
            'record_scope_rule' => 'own',
            'report_usage' => 'RT report',
            'greek_key' => 'ελληνικό_' . $key,
            'help_key' => 'flinkiso_catalog.help.' . $key,
            'help_source_en' => 'Round trip help',
            'greek_coverage' => 'complete',
            'notes' => "Notes with \"quotes\",\nnewline,\ttab and العربية",
            'display_order' => 123,
            'default_value' => 'approved',
            'editable' => true,
            'visibility_rule' => 'common_status = approved',
            'lookup_source' => 'rt_lookup_source',
            'reporting_meta' => json_encode(['column' => $key, 'sortable' => true]),
            'import_export_key' => 'rt_import_' . $key,
            'version' => 5,
            'audit_required' => true,
            'write_policy' => 'ordinary',
            'import_api_rule' => 'validate_as_user_input',
        ]);
        $field->clauses()->sync([$clause->id]);
        $field->editions()->sync([$edition->id]);
        $field->validationRules()->sync([$rule->id]);

        return $field;
    }
}

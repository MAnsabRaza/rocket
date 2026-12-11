<?php

namespace Tests\Feature\M14;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * M14.4 EC1-EC8: edge cases. Additive verification only; no M12.8 changes.
 */
class M14CatalogEdgeCaseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private CatalogDefinitionExchangeService $exchange;

    protected function setUp(): void
    {
        parent::setUp();

        User::whereKey(1)->orWhere('email', 'm14-edge@example.test')->delete();
        $this->admin = User::forceCreate([
            'id' => 1, 'full_name' => 'M14 Edge', 'role_name' => 'admin', 'role_id' => 1,
            'email' => 'm14-edge@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time(),
        ]);
        Gate::define('admin_iso_catalog_import_export', fn (User $user) => (int) $user->id === 1);
        $this->actingAs($this->admin);
        $this->exchange = app(CatalogDefinitionExchangeService::class);
    }

    /** EC1: 100 standards + 1000 fields. */
    public function testEC1LargeCatalog(): void
    {
        $payload = $this->emptyBundle();
        $standards = [];
        for ($i = 1; $i <= 100; $i++) {
            $standards[] = ['code' => 'S' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'title' => 'Standard ' . $i, 'is_active' => true];
        }
        $fields = [];
        for ($i = 1; $i <= 1000; $i++) {
            $standard = $standards[($i - 1) % count($standards)]['code'];
            $fields[] = $this->fieldRow('field_' . $i, $standard);
        }
        $payload['standards'] = $standards;
        $payload['fields'] = $fields;

        $start = microtime(true);
        $counts = $this->exchange->import($this->encode($payload), $this->admin);
        $elapsed = microtime(true) - $start;

        $this->assertSame(100, $counts['standards']);
        $this->assertSame(1000, $counts['fields']);
        $this->assertSame(100, DB::table('iso_catalog_standards')->count());
        $this->assertSame(1000, DB::table('iso_catalog_fields')->count());
        $this->assertSame(['field_1', 'field_1000'], DB::table('iso_catalog_fields')->whereIn('technical_key', ['field_1', 'field_1000'])->orderBy('technical_key')->pluck('technical_key')->all());
        $this->assertLessThan(30.0, $elapsed, 'EC1 large catalog import should complete in <30s.');
        $this->assertSame(1000, count($this->exchange->export()['fields']));
    }

    /** EC2: Unicode names (Arabic, Greek, Chinese, emoji). */
    public function testEC2UnicodeNames(): void
    {
        $payload = $this->emptyBundle();
        $payload['modules'][] = [
            'technical_key' => 'unicode_module',
            'name' => [
                'en' => 'Quality ✅',
                'ar' => 'الجودة',
                'el' => 'Ποιότητα',
                'zh' => '质量',
                'emoji' => '🚀🔥✨',
            ],
            'description' => ['en' => 'Unicode', 'ar' => 'عربي', 'el' => 'Ελληνικά', 'zh' => '中文'],
            'is_active' => true,
        ];
        $payload['field_groups'][] = [
            'technical_key' => 'unicode_group',
            'module_key' => 'unicode_module',
            'name' => ['en' => 'Unicode group', 'ar' => 'مجموعة', 'el' => 'Ομάδα', 'zh' => '群组', 'emoji' => '✅'],
            'display_order' => 1,
        ];
        $payload['fields'][] = array_merge($this->fieldRow('unicode_field'), [
            'field_group_key' => 'unicode_group',
            'module_key' => 'unicode_module',
            'label_en' => 'Quality ✅ الجودة Ποιότητα 质量 🚀',
            'notes' => 'Arabic العربية Greek Ελληνικά Chinese 中文 emoji 😀🚀✨',
        ]);

        $this->exchange->import($this->encode($payload), $this->admin);
        $export = $this->exchange->export();
        $module = collect($export['modules'])->firstWhere('technical_key', 'unicode_module');
        $field = collect($export['fields'])->firstWhere('technical_key', 'unicode_field');

        $this->assertEquals($payload['modules'][0]['name'], $module['name']);
        $this->assertEquals($payload['modules'][0]['description'], $module['description']);
        $this->assertSame($payload['fields'][0]['label_en'], $field['label_en']);
        $this->assertSame($payload['fields'][0]['notes'], $field['notes']);
        $this->assertSame('unicode_group', $field['field_group_key']);
    }

    /** EC3: duplicate technical keys are clear errors; failed import rolls back. */
    public function testEC3DuplicateTechnicalKey(): void
    {
        $payload = $this->emptyBundle();
        $payload['modules'][] = ['technical_key' => 'duplicate_module', 'name' => ['en' => 'Duplicate'], 'is_active' => true];
        $this->exchange->import($this->encode($payload), $this->admin);
        $countBefore = DB::table('iso_catalog_modules')->count();

        $invalid = $this->emptyBundle();
        $invalid['standards'][] = ['code' => 'ROLLBACK_S', 'title' => 'Rollback standard', 'is_active' => true];
        $invalid['modules'][] = ['technical_key' => 'duplicate_module', 'name' => ['en' => 'Duplicate'], 'is_active' => true];

        try {
            $this->exchange->import($this->encode($invalid), $this->admin);
            $this->fail('Duplicate technical key must be rejected.');
        } catch (ValidationException $e) {
            $message = implode(' | ', $this->messages($e));
            $this->assertStringContainsString('Duplicate module: duplicate_module.', $message);
            $this->assertStringContainsString('Duplicate', $message);
        }

        $this->assertSame($countBefore, DB::table('iso_catalog_modules')->count());
        $this->assertDatabaseMissing('iso_catalog_standards', ['code' => 'ROLLBACK_S']);
    }

    /** EC4: missing references are clear and transaction-safe. */
    public function testEC4MissingReference(): void
    {
        $payload = $this->emptyBundle();
        $payload['standards'][] = ['code' => 'MISSING_REF', 'title' => 'Missing ref', 'is_active' => true];
        $field = $this->fieldRow('missing_reference_field');
        $field['lookup_key'] = 'missing_lookup';
        $payload['fields'][] = $field;

        try {
            $this->exchange->import($this->encode($payload), $this->admin);
            $this->fail('Missing lookup reference must be rejected.');
        } catch (ValidationException $e) {
            $message = implode(' | ', $this->messages($e));
            $this->assertStringContainsString('fields[0] references unknown lookup: missing_lookup.', $message);
            $this->assertStringContainsString('missing_lookup', $message);
        }

        $this->assertDatabaseMissing('iso_catalog_fields', ['technical_key' => 'missing_reference_field']);
        $this->assertDatabaseMissing('iso_catalog_standards', ['code' => 'MISSING_REF']);
    }

    /**
     * EC5: LIMITATION - M12.8 import performs no circular-dependency detection.
     * A cyclic bundle is imported verbatim instead of being rejected. This is a
     * documented limitation (see docs/M14.4_Limitations.md); fixing it requires a
     * change to the frozen M12.8 service, which R1 forbids.
     */
    public function testEC5CircularDependencyAcceptedAsKnownLimitation(): void
    {
        $payload = $this->emptyBundle();
        $payload['fields'][] = $this->fieldRow('cycle_a');
        $payload['fields'][] = $this->fieldRow('cycle_b');
        $payload['field_dependencies'][] = [
            'field_key' => 'cycle_a', 'depends_on_field_key' => 'cycle_b',
            'dependency_type' => 'required_when', 'expression' => 'cycle_b = approved', 'parameters' => null,
        ];
        $payload['field_dependencies'][] = [
            'field_key' => 'cycle_b', 'depends_on_field_key' => 'cycle_a',
            'dependency_type' => 'required_when', 'expression' => 'cycle_a = approved', 'parameters' => null,
        ];

        // Documented limitation: the cycle is accepted without a validation error.
        $this->exchange->import($this->encode($payload), $this->admin);

        $this->assertDatabaseHas('iso_catalog_fields', ['technical_key' => 'cycle_a']);
        $this->assertDatabaseHas('iso_catalog_fields', ['technical_key' => 'cycle_b']);
        $this->assertSame(2, DB::table('iso_catalog_field_dependencies')->count(), 'Cyclic dependencies are persisted verbatim (known limitation).');
    }

    /** EC6: empty catalog exports valid empty JSON and imports back. */
    public function testEC6EmptyCatalog(): void
    {
        $export = $this->exchange->export();
        $sections = ['standards', 'editions', 'clauses', 'modules', 'field_groups', 'fields', 'lookups', 'validation_rules', 'dependencies', 'field_dependencies'];

        foreach ($sections as $section) {
            $this->assertSame([], $export[$section], $section);
        }
        $this->assertSame(CatalogDefinitionExchangeService::FORMAT, $export['format']);

        $json = $this->encode($export);
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(CatalogDefinitionExchangeService::SCHEMA_VERSION, $decoded['schema_version']);

        $counts = $this->exchange->import($json, $this->admin);
        $this->assertSame(0, $counts['standards']);
        $this->assertSame(0, $counts['fields']);
        $this->assertSame(0, $counts['dependencies']);
        $this->assertSame(0, $counts['total']);
    }

    /** EC7: quotes, newlines, tabs and Unicode in text fields. */
    public function testEC7SpecialCharacters(): void
    {
        $special = "Quote \" single ' backslash \\ newline\nline2\ttab Unicode العربية Ελληνικά 中文 😀";
        $payload = $this->emptyBundle();
        $payload['modules'][] = [
            'technical_key' => 'special_chars_module',
            'name' => ['en' => $special, 'ar' => 'العربية', 'el' => 'Ελληνικά'],
            'description' => ['en' => $special],
            'is_active' => true,
        ];
        $payload['fields'][] = array_merge($this->fieldRow('special_chars_field'), [
            'module_key' => 'special_chars_module',
            'label_en' => $special,
            'notes' => $special,
            'help_source_en' => $special,
            'report_usage' => $special,
            'default_value' => $special,
        ]);

        $this->exchange->import($this->encode($payload), $this->admin);
        $export = $this->exchange->export();
        $module = collect($export['modules'])->firstWhere('technical_key', 'special_chars_module');
        $field = collect($export['fields'])->firstWhere('technical_key', 'special_chars_field');

        $this->assertSame($special, $module['name']['en']);
        $this->assertSame($special, $module['description']['en']);
        $this->assertSame($special, $field['label_en']);
        $this->assertSame($special, $field['notes']);
        $this->assertSame($special, $field['help_source_en']);
        $this->assertSame($special, $field['report_usage']);
        $this->assertSame($special, $field['default_value']);
    }

    /** EC8: 5000-character text fields. */
    public function testEC8MaxLength(): void
    {
        $notes = str_repeat('n', 5000);
        $help = str_repeat('h', 5000);
        $reportUsage = str_repeat('r', 5000);
        $default = str_repeat('d', 5000);

        $payload = $this->emptyBundle();
        $payload['fields'][] = array_merge($this->fieldRow('max_length_field'), [
            'notes' => $notes,
            'help_source_en' => $help,
            'report_usage' => $reportUsage,
            'default_value' => $default,
        ]);

        $this->exchange->import($this->encode($payload), $this->admin);
        $export = $this->exchange->export();
        $field = collect($export['fields'])->firstWhere('technical_key', 'max_length_field');

        $this->assertSame(5000, strlen($field['notes']));
        $this->assertSame($notes, $field['notes']);
        $this->assertSame($help, $field['help_source_en']);
        $this->assertSame($reportUsage, $field['report_usage']);
        $this->assertSame($default, $field['default_value']);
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
    private function fieldRow(string $key, ?string $standardCode = null): array
    {
        return [
            'technical_key' => $key,
            'label_key' => 'flinkiso_catalog.fields.' . $key,
            'label_en' => 'Round trip ' . $key,
            'data_type' => 'string',
            'required_rule' => 'optional',
            'reusable_scope' => 'module',
            'status' => 'proposed',
            'standard_code' => $standardCode,
            'module_key' => null,
            'field_group_key' => null,
            'lookup_key' => null,
            'validation_rule_ids' => [],
            'clauses' => [],
            'editions' => [],
        ];
    }

    /** @param array<string, mixed> $value */
    private function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array<int, string> */
    private function messages(ValidationException $e): array
    {
        $messages = [];
        foreach ($e->errors() as $values) {
            foreach ((array) $values as $value) {
                $messages[] = is_scalar($value) ? (string) $value : (json_encode($value) ?: '');
            }
        }

        return $messages;
    }
}

<?php

namespace Tests\Feature\M15;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\FlinkISO\DynamicForm\CatalogSchemaService;
use App\Services\FlinkISO\DynamicForm\ValidationMapper;
use App\Services\IsoCatalog\CatalogCache;
use App\Services\IsoCatalog\WritePolicyEnforcer;
use App\View\Components\Flinkiso\DynamicRecordForm;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * M15.1 Field Rendering Verification (F1-F3). Verification only.
 * Renders the real M12 dynamic form (Blade + DynamicRecordForm + CatalogSchemaService)
 * for all 17 modules in en / el / ar. No application, lang or catalog changes.
 */
class M15FieldRenderingTest extends TestCase
{
    use RefreshDatabase;

    private const LOCALES = ['en', 'el', 'ar'];
    private const RAW_KEY_PATTERN = '/\bflinkiso\.[A-Za-z0-9_.-]+/';

    protected function setUp(): void
    {
        parent::setUp();
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        app(CatalogCache::class)->bump();
        $this->app['blade.compiler']->component('dynamic-record-form', DynamicRecordForm::class);
    }

    /** @return array{0:int,1:int} module id, edition id */
    private function moduleAndEdition(IsoCatalogModule $module): array
    {
        $standard = IsoCatalogStandard::query()->where('code', 'ISO9001')->first()
            ?? IsoCatalogStandard::query()->where('is_active', true)->firstOrFail();
        $edition = IsoCatalogEdition::query()
            ->where('standard_id', $standard->id)
            ->where('version_year', 2026)
            ->first()
            ?? IsoCatalogEdition::query()->where('standard_id', $standard->id)->where('is_active', true)->firstOrFail();
        return [$module->id, $edition->id];
    }

    private function renderForm(IsoCatalogModule $module, int $editionId, string $locale, ?int $recordId = null): string
    {
        App::setLocale($locale);
        app(CatalogCache::class)->bump();

        $html = Blade::render(
            '<x-dynamic-record-form :module-id="$moduleId" :edition-id="$editionId" :record-id="$recordId" :catalog-version-id="null" :locale="$locale" />',
            ['moduleId' => $module->id, 'editionId' => $editionId, 'recordId' => $recordId, 'locale' => $locale]
        );
        return $html;
    }

    // ---------------------------------------------------------------- F1
    public function testF1AllFieldsRenderTest(): void
    {
        $modules = IsoCatalogModule::query()->where('is_active', true)->orderBy('id')->get();
        $this->assertCount(17, $modules, '17 active modules.');

        $schema = app(CatalogSchemaService::class);
        $mapper = app(ValidationMapper::class);

        $problems = [];
        $renderedKeysScan = [];
        $perModuleReport = [];

        foreach ($modules as $module) {
            [$moduleId, $editionId] = $this->moduleAndEdition($module);
            $moduleKey = $module->technical_key;

            $fields = $schema->fieldsForModule($moduleId, $editionId);
            $moduleFields = array_values(array_filter($fields, fn (IsoCatalogField $f) => $f->module_key === $moduleKey || $f->module_key === 'ALL'));

            // The renderer queries exactly these fields; independently verify the complete per-module set.
            $dbKeys = DB::table('iso_catalog_fields')
                ->where('status', 'active')
                ->where(function ($q) use ($moduleKey) { $q->where('module_key', $moduleKey)->orWhere('module_key', 'ALL'); })
                ->pluck('technical_key')->all();
            sort($dbKeys);
            $renderedSchemaKeys = array_values(array_map(fn (IsoCatalogField $f) => $f->technical_key, $fields));
            sort($renderedSchemaKeys);
            if ($renderedSchemaKeys !== $dbKeys) $problems[] = [$moduleKey, 'field-set', $dbKeys, $renderedSchemaKeys];

            // Field counts per module = M11 §2.1 + 15 common.
            $moduleSpecificCount = DB::table('iso_catalog_fields')->where('status', 'active')->where('module_key', $moduleKey)->count();
            $commonCount = DB::table('iso_catalog_fields')->where('status', 'active')->where('module_key', 'ALL')->count();
            if ($commonCount !== 15) $problems[] = [$moduleKey, 'common-count', 15, $commonCount];

            $component = app(DynamicRecordForm::class, ['moduleId' => $moduleId, 'editionId' => $editionId, 'recordId' => null, 'catalogVersionId' => null, 'locale' => 'en']);
            App::setLocale('en');

            $fieldReport = [];
            foreach ($fields as $field) {
                $key = $field->technical_key;

                // 1. Correct input type.
                $actualType = $this->renderedInputType($component, $field);
                if ($actualType === '') $problems[] = [$moduleKey, $key, 'input-type', $actualType];
                $fieldReport[$key] = ['type' => $actualType, 'label_key' => $field->label_key, 'help_key' => $field->help_key];

                // 2. Correct label key + help key.
                if (trim((string)$field->label_key) === '') { $problems[] = [$moduleKey, $key, 'label_key', 'empty']; }
                if (trim((string)($field->help_key ?? '')) === '') { $problems[] = [$moduleKey, $key, 'help_key', 'empty']; }
                if ($field->label_key && !Lang::has((string)$field->label_key, 'en')) $problems[] = [$moduleKey, $key, 'label_key', $field->label_key . ' missing translation'];
                if ($field->help_key && !Lang::has((string)$field->help_key, 'en')) $problems[] = [$moduleKey, $key, 'help_key', $field->help_key . ' missing translation'];
                $renderedLabel = $component->label($field);
                $renderedHelp = $component->fieldHelp($field);
                if (trim($renderedLabel) === '' || $renderedLabel === $field->label_key) $problems[] = [$moduleKey, $key, 'rendered-label', $renderedLabel];
                // Help may legitimately render empty only if no source; M12 seeds help; require non-empty + not raw key.
                if (trim($renderedHelp) === '') $problems[] = [$moduleKey, $key, 'rendered-help', 'empty'];
                if (str_contains($renderedHelp, 'flinkiso.')) $problems[] = [$moduleKey, $key, 'rendered-help-raw-key', $renderedHelp];

                // 3. Required flag.
                $requiredRule = (string)$field->required_rule;
                if (!in_array($requiredRule, ['always', 'conditional', 'optional'], true)) $problems[] = [$moduleKey, $key, 'required_rule', $requiredRule];
                $isRequired = $component->isRequired($field);
                if ($requiredRule === 'always' && !$isRequired) $problems[] = [$moduleKey, $key, 'required', 'always field not required'];
                if ($requiredRule === 'optional' && $isRequired) $problems[] = [$moduleKey, $key, 'required', 'optional field required'];
                if ($requiredRule === 'conditional') {
                    $condition = (string)($field->required_condition ?? '');
                    if (trim($condition) === '') $problems[] = [$moduleKey, $key, 'required_condition', 'conditional without condition'];
                    // Component uses its actual draft record_data; verify against independent evaluation.
                    $recordData = ['common_status' => 'draft'];
                    $independent = $mapper->isRequired($field, $recordData, $moduleKey);
                    // component's own record_data has common_status=draft too; allow either against independently evaluated value
                    if ($isRequired !== $independent) $problems[] = [$moduleKey, $key, 'required-conditional', ['component' => $isRequired, 'independent' => $independent]];
                }

                // 4. Lookup options.
                if ($field->data_type === 'enum') {
                    $field->loadMissing('lookup.activeValues');
                    $expectedValues = $field->lookup?->activeValues->pluck('value_key')->map(fn ($v) => (string)$v)->all() ?? [];
                    $options = $component->lookupOptions($field);
                    $actualValues = array_map(fn ($o) => (string)$o['value'], $options);
                    sort($expectedValues); sort($actualValues);
                    if ($expectedValues !== $actualValues) $problems[] = [$moduleKey, $key, 'lookup-options', ['expected' => $expectedValues, 'actual' => $actualValues]];
                    foreach ($options as $option) {
                        if (trim((string)$option['label']) === '') $problems[] = [$moduleKey, $key, 'lookup-option-label', $option];
                        if ($option['label'] === $option['value'] || str_contains((string)$option['label'], 'flinkiso.')) $problems[] = [$moduleKey, $key, 'lookup-option-raw-key', $option];
                    }
                } elseif (str_starts_with((string)$field->data_type, 'relation:')) {
                    $target = $field->relation_target ?: substr((string)$field->data_type, strlen('relation:'));
                    if (!in_array($target, ['users', 'departments', 'processes'], true)) $problems[] = [$moduleKey, $key, 'relation-target', $target];
                    $options = $component->relationOptions($field); // must run cleanly; empty DB option lists are valid
                    if (!is_array($options)) $problems[] = [$moduleKey, $key, 'relation-options', 'not array'];
                }
            }

            $perModuleReport[$moduleKey] = ['module_specific' => $moduleSpecificCount, 'common' => $commonCount, 'total' => count($fields)];

            // Render real output for no-raw-key scan (empty draft renders conditional-visible subset; schema checks cover rest).
            $html = $this->renderForm($module, $editionId, 'en');
            $renderedKeysScan[$moduleKey] = $this->extractRenderedFieldKeys($html);
            if (preg_match_all(self::RAW_KEY_PATTERN, $html, $m)) {
                $problems[] = [$moduleKey, 'rendered', 'raw-flinkiso-keys', array_values(array_unique($m[0]))];
            }
        }

        if ($problems) fwrite(STDERR, "\nF1 problems=" . count($problems) . "\n" . json_encode(array_slice($problems, 0, 60), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $this->assertSame([], $problems, 'Every field renders with correct type/label/help/required/lookup; no raw keys.');
    }

    private function renderedInputType(DynamicRecordForm $component, IsoCatalogField $field): string
    {
        $type = (string)$field->data_type;
        if ($type === 'json') return 'json-schema-editor';
        if ($type === 'enum') return 'select-enum';
        if (str_starts_with($type, 'relation:')) return 'select-relation';
        if ($type === 'attachment') return 'file';
        if ($component->isTextarea($field)) return 'textarea';
        return $component->inputType($field); // checkbox|number|date|datetime-local|text
    }

    /** @return array<int,string> */
    private function extractRenderedFieldKeys(string $html): array
    {
        $keys = [];
        if (preg_match_all('/data-field-key="([^"]+)"/', $html, $m)) $keys = array_values(array_unique($m[1]));
        return $keys;
    }

    // ---------------------------------------------------------------- F2
    public function testF2LocaleRenderingTest(): void
    {
        $modules = IsoCatalogModule::query()->where('is_active', true)->orderBy('id')->get();
        $problems = [];
        $ltrGapModules = [];

        // Find an edition shared by all modules.
        $standard = IsoCatalogStandard::query()->where('code', 'ISO9001')->firstOrFail();
        $edition = IsoCatalogEdition::query()->where('standard_id', $standard->id)->where('version_year', 2026)->firstOrFail();

        foreach ($modules as $module) {
            $moduleKey = $module->technical_key;
            [, $editionId] = $this->moduleAndEdition($module);

            foreach (self::LOCALES as $locale) {
                $html = $this->renderForm($module, $editionId, $locale);
                $expectedDir = $locale === 'ar' ? 'rtl' : 'ltr';

                if (!preg_match('/\bdir="' . $expectedDir . '"/', $html)) $problems[] = [$moduleKey, $locale, 'dir', $expectedDir];
                if (!str_contains($html, 'dir="' . $expectedDir . '"')) $problems[] = [$moduleKey, $locale, 'dir-substring', $expectedDir];
                if ($locale === 'ar' && !preg_match('/\bdir="rtl"/', $html)) $problems[] = [$moduleKey, $locale, 'ar-dir-rtl'];
                if ($locale !== 'ar' && !preg_match('/\bdir="ltr"/', $html)) $problems[] = [$moduleKey, $locale, 'ltr-dir-ltr'];
                if (!str_contains($html, 'data-locale="' . $locale . '"')) $problems[] = [$moduleKey, $locale, 'data-locale'];
                if (preg_match_all(self::RAW_KEY_PATTERN, $html, $m)) $problems[] = [$moduleKey, $locale, 'raw-flinkiso-keys', array_values(array_unique($m[0]))];

                // Locale-specific rendering smoke checks: rendered labels/help are non-empty; ar/el/en don't leak raw key.
                if (trim(strip_tags($html)) === '') $problems[] = [$moduleKey, $locale, 'empty-render'];

                if ($locale === 'ar') {
                    // Requirement: numbers and technical keys inside RTL are wrapped for LTR isolation.
                    $hasBdiLtr = (bool)preg_match('/<(?:bdi|bdo)\b[^>]*\bdir="ltr"[^>]*>/i', $html);
                    $hasLtrIsolateClass = (bool)preg_match('/\bclass="[^"]*(?:ltr|isolate|numeric|technical-key)[^"]*"/i', $html);
                    $hasUnicodeBidi = str_contains($html, 'unicode-bidi') || str_contains($html, 'unicodeBidi');
                    if (!$hasBdiLtr && !$hasLtrIsolateClass && !$hasUnicodeBidi) {
                        $ltrGapModules[] = $moduleKey;
                        $problems[] = [$moduleKey, $locale, 'ltr-isolation', 'no <bdi dir="ltr">/<bdo dir="ltr">, no LTR-isolation class, no unicode-bidi for rendered numbers/technical keys'];
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_filter($problems, fn ($p) => ($p[2] ?? '') !== 'ltr-isolation')), 'Locale dir + rendering checks.');

        // The LTR-isolation sub-check, strict (do not hide a genuine rendering gap).
        if ($ltrGapModules) fwrite(STDERR, "\nF2 LTR-isolation gap modules: " . implode(', ', array_values(array_unique($ltrGapModules))));
        $this->assertSame([], array_values(array_filter($problems, fn ($p) => ($p[2] ?? '') === 'ltr-isolation')), 'Numbers and technical keys inside RTL wrapped for LTR isolation.');
    }

    // ---------------------------------------------------------------- F3
    public function testF3ReadOnlyAndSystemFieldTest(): void
    {
        $modules = IsoCatalogModule::query()->where('is_active', true)->orderBy('id')->get();

        $protected = IsoCatalogField::query()->whereIn('write_policy', ['system_only', 'workflow_only'])->get();
        $systemOnly = $protected->filter(fn ($f) => $f->write_policy === 'system_only')->pluck('technical_key')->all();
        $workflowOnly = $protected->filter(fn ($f) => $f->write_policy === 'workflow_only')->pluck('technical_key')->all();
        sort($systemOnly); sort($workflowOnly);
        $this->assertSame(['common_created_by', 'common_created_date'], $systemOnly);
        $this->assertSame(['common_approval_date', 'common_approved_by', 'common_review_date', 'common_reviewed_by', 'common_status'], $workflowOnly);

        // Rendered readonly + aria-readonly on protected fields that render (all modules share common fields).
        $renderedProtectedKeys = [];
        $problems = [];
        $firstModule = $modules->firstOrFail();
        [, $editionId] = $this->moduleAndEdition($firstModule);
        $html = $this->renderForm($firstModule, $editionId, 'en');
        $renderedKeys = $this->extractRenderedFieldKeys($html);
        foreach ($protected as $field) {
            $key = $field->technical_key;
            $this->assertTrue($field->isProtected(), "{$key} isProtected");
            if (!in_array($key, $renderedKeys, true)) continue; // conditional protected fields not visible in empty draft
            $renderedProtectedKeys[] = $key;
            // Find the field group block.
            $pattern = '/data-field-key="' . preg_quote($key, '/') . '"(.*?)<\/div>/s';
            // Block begins at data-field-key; inspect from data-field-key up to first inner element rendering.
            $start = strpos($html, 'data-field-key="' . $key . '"');
            $segment = $start === false ? '' : substr($html, $start, 2000);
            // readonly + aria-readonly appear on the input/select/json inside; inspect segment up to first input/select/textarea.
            if (!preg_match('/\breadonly\b/i', $segment) && !preg_match('/\baria-readonly="true"/i', $segment)) $problems[] = [$key, 'rendered readonly'];
            if (!preg_match('/\baria-readonly="true"/i', $segment)) $problems[] = [$key, 'rendered aria-readonly'];
            if (!str_contains($segment, 'data-write-policy="' . $field->write_policy . '"') && !preg_match('/data-write-policy="' . preg_quote((string)$field->write_policy, '/') . '"/', substr($html, 0, (int)$start + 200))) {
                // data-write-policy sits on data-field-key itself; check before $start area.
                $prefix = substr($html, max(0, (int)$start - 200), 400);
                if (!str_contains($prefix, 'data-write-policy="' . $field->write_policy . '"')) $problems[] = [$key, 'rendered data-write-policy'];
            }
        }
        $this->assertContains('common_created_by', $renderedKeys, 'system_only common_created_by rendered');
        $this->assertContains('common_created_date', $renderedKeys, 'system_only common_created_date rendered');
        $this->assertContains('common_status', $renderedKeys, 'workflow_only common_status rendered');
        $this->assertSame([], $problems, 'Protected fields render readonly + aria-readonly + data-write-policy.');
        $this->assertContains('common_created_by', $renderedProtectedKeys);
        $this->assertContains('common_status', $renderedProtectedKeys);

        // Server-side per policy. WritePolicyEnforcer is the shared form + API sanitizer.
        $enforcer = app(WritePolicyEnforcer::class);

        // system_only: rejected? Policy = server_sets_ignore_input; values are silently removed + server replaced.
        $systemPayload = ['common_created_by' => 99999, 'common_created_date' => '1999-01-01', 'record_data' => ['common_created_by' => 99999, 'common_created_date' => '1999-01-01', 'foo' => 'bar']];
        $clean = $enforcer->sanitize($systemPayload);
        $this->assertArrayNotHasKey('common_created_by', $clean);
        $this->assertArrayNotHasKey('common_created_date', $clean);
        $this->assertArrayNotHasKey('common_created_by', $clean['record_data']);
        $this->assertArrayNotHasKey('common_created_date', $clean['record_data']);
        $this->assertSame('bar', $clean['record_data']['foo']);
        // OR acceptable per policy: not workflow_only rejection for system_only.
        try { $enforcer->sanitize(['common_created_by' => 99999]); } catch (\DomainException $e) { $this->fail('system_only must be server_overwritten/ignored, not rejected: ' . $e->getMessage()); }

        // workflow_only: submitted value rejected (must come from WorkflowEngine::transition()).
        foreach (['common_status', 'common_approved_by', 'common_approval_date', 'common_reviewed_by', 'common_review_date'] as $key) {
            foreach ([[$key => 'x'], ['record_data' => [$key => 'x']]] as $payload) {
                try { $enforcer->sanitize($payload); $this->fail("{$key} workflow_only submission must be rejected."); }
                catch (\DomainException $e) { $this->assertStringContainsString('workflow_only', $e->getMessage()); }
            }
        }
    }
}

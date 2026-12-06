<?php

namespace Tests\Feature\M13;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogValidationRule;
use App\Services\IsoCatalog\CrossFieldValidationEngine;
use App\Services\IsoCatalog\Reports\ComplianceStatusReportService;
use App\Services\IsoCatalog\ValidationEngine;
use App\User;
use App\View\Components\Flinkiso\DynamicRecordForm;
use Database\Seeders\M12\M12CatalogSeeder;
use Database\Seeders\M13\HelpTextSeeder;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** M13.5 final integration tests I1-I6. Additive only; no app changes. */
class M13IntegrationTest extends TestCase
{
    use RefreshDatabase;

    /** I1 rendered forms in en/el/ar; all help keys exist and are non-empty; no raw keys. */
    public function testI1FormRenderingWithHelpTexts(): void
    {
        $this->seedCatalog();
        $keys = HelpTextSeeder::TECHNICAL_KEYS;
        $this->assertCount(141, $keys);

        foreach (['en', 'el', 'ar'] as $locale) {
            app()->setLocale($locale);
            $html = $this->renderForm($locale);
            $this->assertNotSame('', trim($html), $locale);
            $this->assertStringNotContainsString('flinkiso.', $html, $locale);

            foreach ($keys as $key) {
                $value = __('flinkiso.help.' . $key);
                $this->assertIsString($value, "$locale flinkiso.help.$key");
                $this->assertNotSame('', trim($value), "$locale flinkiso.help.$key");
                $this->assertStringNotContainsString('flinkiso.', $value, "$locale flinkiso.help.$key");
                $this->assertStringNotContainsString('flinkiso.help.' . $key, $html, "$locale $key raw key");
            }
        }
    }

    /** I2 validation errors in en/el/ar are translated; no raw keys; placeholders replaced. */
    public function testI2ValidationMessagesInAllLanguages(): void
    {
        foreach (['en', 'el', 'ar'] as $locale) {
            app()->setLocale($locale);
            $field = $this->field('common_status', 'Status', 'VR-001', []);
            $field->setRelation('validationRules', collect());
            $field->setRelation('dependencies', collect());
            $field->required_rule = 'always';

            try {
                app(ValidationEngine::class)->validate(['common_status' => ''], [$field], 'planning');
                $this->fail("Expected validation failure for $locale");
            } catch (ValidationException $e) {
                $message = implode(' ', $e->errors()['common_status'] ?? []);
                $fieldLabel = __('flinkiso.fields.common_status');
                $expected = __('flinkiso.validation.required', ['field' => $fieldLabel]);
                $this->assertNotSame('', trim($message), $locale);
                $this->assertStringNotContainsString('flinkiso.', $message, $locale);
                $this->assertDoesNotMatchRegularExpression('/:[a-z_]+/', $message, $locale . ' ' . $message);
                $this->assertStringContainsString($expected, $message, $locale . ' ' . $message);
            }
        }
    }

    /** I3 cross-field validation works in en/el/ar. */
    public function testI3CrossFieldValidationWorking(): void
    {
        foreach (['en', 'el', 'ar'] as $locale) {
            app()->setLocale($locale);
            $e = app(CrossFieldValidationEngine::class);

            $this->assertTrue($e->evaluateExpression('common_status = approved AND common_department IS NOT NULL', ['common_status' => 'approved', 'common_department' => 'QA'], 'planning'), $locale);
            $this->assertFalse($e->evaluateExpression('common_status = approved AND common_department IS NOT NULL', ['common_status' => 'draft', 'common_department' => 'QA'], 'planning'), $locale);
            $this->assertTrue($e->evaluateExpression('perf_target_value >= perf_metric_value', ['perf_target_value' => 10, 'perf_metric_value' => 5]), $locale);
            $this->assertFalse($e->evaluateExpression('perf_target_value >= perf_metric_value', ['perf_target_value' => 5, 'perf_metric_value' => 10]), $locale);
            $this->assertTrue($e->evaluateExpression('status_in(submitted,returned)', ['common_status' => 'submitted'], 'planning'), $locale);
        }
    }

    /** I4 no raw flinkiso.* keys in rendered forms/reports in en/el/ar. */
    public function testI4NoRawKeysAnywhere(): void
    {
        $this->seedCatalog();
        $modules = IsoCatalogModule::query()->get();
        $this->assertNotEmpty($modules);

        foreach (['en', 'el', 'ar'] as $locale) {
            app()->setLocale($locale);

            foreach ($modules as $module) {
                $html = $this->renderForm($locale, $module->technical_key, (int) $module->id);
                foreach (['flinkiso.', 'flinkiso.fields.', 'flinkiso.help.', 'flinkiso.lookups.', 'flinkiso.validation.', 'flinkiso.pdf.', 'flinkiso.catalog.', 'flinkiso.reports.'] as $raw) {
                    $this->assertStringNotContainsString($raw, $html, $locale . ':' . $module->technical_key . ':' . $raw);
                }
            }

            $payload = app(ComplianceStatusReportService::class)->build($this->admin());
            // Raw-key check applies to rendered/user-facing output, not internal `title_key` metadata.
            $this->assertStringNotContainsString('flinkiso.', (string) ($payload['title'] ?? ''), $locale . ' report title');
            $renderedLabels = json_encode($payload['column_labels'] ?? [], JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('flinkiso.', (string) $renderedLabels, $locale . ' report columns');
            foreach (($payload['column_labels'] ?? []) as $label) {
                $this->assertStringNotContainsString('flinkiso.', (string) $label, $locale . ' column');
            }
        }
    }

    /** I5 Arabic renders dir="rtl"; no raw keys. */
    public function testI5RtlRenderingForArabic(): void
    {
        $this->seedCatalog();
        app()->setLocale('ar');
        $html = $this->renderForm('ar');
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringNotContainsString('dir="ltr"', $html);
        $this->assertStringNotContainsString('flinkiso.', $html);
    }

    /** I6 English + Greek render dir="ltr"; not rtl. */
    public function testI6LtrRenderingForGreekAndEnglish(): void
    {
        $this->seedCatalog();
        foreach (['en', 'el'] as $locale) {
            app()->setLocale($locale);
            $html = $this->renderForm($locale);
            $this->assertStringContainsString('dir="ltr"', $html, $locale);
            $this->assertStringNotContainsString('dir="rtl"', $html, $locale);
            $this->assertStringNotContainsString('flinkiso.', $html, $locale);
        }
    }

    private function seedCatalog(): void
    {
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
    }

    private function renderForm(string $locale, ?string $moduleKey = 'planning', ?int $moduleId = null): string
    {
        $this->app['blade.compiler']->component('dynamic-record-form', DynamicRecordForm::class);
        $module = $moduleId !== null
            ? IsoCatalogModule::findOrFail($moduleId)
            : IsoCatalogModule::where('technical_key', $moduleKey)->firstOrFail();
        $edition = IsoCatalogEdition::where('version_year', 2026)->firstOrFail();

        return Blade::render('<x-dynamic-record-form module_id="' . $module->id . '" edition_id="' . $edition->id . '" :record_id="null" :catalog_version_id="null" locale="' . $locale . '" />');
    }

    private function field(string $key, string $label, string $ruleId, array $params): IsoCatalogField
    {
        $field = new IsoCatalogField(['technical_key' => $key, 'data_type' => 'string:100', 'required_rule' => 'always', 'validation_parameters' => []]);
        $field->setAttribute('id', 1);
        $field->setRelation('validationRules', collect());
        $field->setRelation('dependencies', collect());
        return $field;
    }

    private function admin(): User
    {
        User::whereKey(1)->orWhere('email', 'admin@example.test')->delete();
        $user = User::forceCreate(['id' => 1, 'full_name' => 'Admin', 'role_name' => 'admin', 'role_id' => 1, 'email' => 'admin@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time()]);
        Gate::define('admin_iso_records_export', fn ($u) => (int) $u->id === 1);
        Gate::define('admin_iso_records_list', fn ($u) => (int) $u->id === 1);
        return $user;
    }
}

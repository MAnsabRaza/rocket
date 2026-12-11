<?php

namespace Tests\Feature\M12;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\IsoCatalog\Reports\ComplianceStatusReportService;
use App\User;
use App\View\Components\Flinkiso\DynamicRecordForm;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Tests\FlinkISOHelpers\GreekKeyChecksumCalculator;
use Tests\TestCase;

/** M12.7 translations T1-T7. */
class M12TranslationTest extends TestCase
{
    use RefreshDatabase;

    private array $manifest = [];

    protected function setUp(): void
    {
        parent::setUp();
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        $handle = fopen(base_path('docs/M11_Greek_Coverage_Manifest_v1.4.1.csv'), 'rb');
        $headers = fgetcsv($handle); $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            if ($row['status'] === 'required_before_M12' && trim((string) $row['el']) === '' && str_starts_with((string) $row['key'], 'flinkiso.')) $this->manifest[] = (string) $row['key'];
        }
        fclose($handle);
        $this->assertCount(422, $this->manifest);
    }

    /** T1 */
    public function testT1GreekCoverage(): void
    {
        $tree = require base_path('lang/el/flinkiso.php');
        foreach ($this->manifest as $key) {
            $value = data_get($tree, implode('.', array_slice(explode('.', $key), 1)));
            $this->assertIsString($value, $key);
            $this->assertNotSame('', trim($value), $key);
        }
    }

    /** T2 */
    public function testT2ArabicCoverage(): void
    {
        $tree = require base_path('lang/ar/flinkiso.php');
        foreach ($this->manifest as $key) {
            $value = data_get($tree, implode('.', array_slice(explode('.', $key), 1)));
            $this->assertIsString($value, $key);
            $this->assertNotSame('', trim($value), $key);
        }
    }

    /** T3: the pre-existing 255 non-empty Greek entries are unchanged. */
    public function testT3ExistingGreekRegression(): void
    {
        $baseline = json_decode((string) file_get_contents(base_path('tests/fixtures/flinkiso_m11_greek_baseline.json')), true);
        $entries = GreekKeyChecksumCalculator::snapshot()['entries'];
        $reserved = array_fill_keys($this->manifest, true);
        // M13.4 additive Greek keys are not pre-M12 baseline keys; exclude for 255-key regression.
        $m13_4Added = array_fill_keys([
            'flinkiso.validation.calculated_value',
            'flinkiso.validation.currency',
            'flinkiso.validation.max_length_255',
            'flinkiso.validation.min_max',
            'flinkiso.validation.percentage',
            'flinkiso.validation.phone',
            'flinkiso.validation.url',
        ], true);
        $existing = array_diff_key($entries, $reserved, $m13_4Added);
        ksort($existing, SORT_STRING);
        $this->assertCount($baseline['key_count'], $existing);
        $this->assertSame($baseline['sha256'], hash('sha256', json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
        // No key renamed/removed: the reserved prefix tree also keeps every old key.
        foreach (['iso_content.library', 'units.km', 'validation.required'] as $sample) {
            if (array_key_exists($sample, $entries)) $this->assertNotSame('', (string) $entries[$sample]);
        }
    }

    /** T4 */
    public function testT4NoRawKeys(): void
    {
        foreach (['el', 'ar'] as $locale) {
            app()->setLocale($locale);
            $html = $this->renderForm($locale);
            $this->assertStringNotContainsString('flinkiso.fields.', $html, $locale);
            $this->assertStringNotContainsString('flinkiso.help.', $html, $locale);
            $this->assertStringNotContainsString('flinkiso.lookups.', $html, $locale);
            $payload = app(ComplianceStatusReportService::class)->build($this->admin());
            $this->assertStringNotContainsString('flinkiso.', $payload['title'], $locale);
            foreach ($payload['column_labels'] as $column => $label) $this->assertStringNotContainsString('flinkiso.', $label, $locale . ':' . $column);
        }
    }

    /** T5 */
    public function testT5RtlRendering(): void
    {
        app()->setLocale('ar');
        $html = $this->renderForm('ar');
        $this->assertStringContainsString('dir="rtl"', $html);
    }

    /** T6 */
    public function testT6LtrRendering(): void
    {
        foreach (['el', 'en'] as $locale) {
            app()->setLocale($locale);
            $html = $this->renderForm($locale);
            $this->assertStringContainsString('dir="ltr"', $html, $locale);
            $this->assertStringNotContainsString('dir="rtl"', $html, $locale);
        }
    }

    /** T7 */
    public function testT7TranslationConsistency(): void
    {
        $el = require base_path('lang/el/flinkiso.php');
        $ar = require base_path('lang/ar/flinkiso.php');
        // Same lookup value key uses the same translation across lookup sets.
        foreach (['high', 'medium', 'low', 'critical'] as $value) {
            $this->assertSame(data_get($el, 'lookups.LKP_RISK_LEVEL.' . $value), data_get($el, 'lookups.LKP_IMPACT_SEVERITY.' . $value), 'el ' . $value);
            $this->assertSame(data_get($ar, 'lookups.LKP_RISK_LEVEL.' . $value), data_get($ar, 'lookups.LKP_IMPACT_SEVERITY.' . $value), 'ar ' . $value);
        }
        // Related field labels share the ISO term.
        $this->assertStringContainsString('συμμόρφωσης', data_get($el, 'fields.nc_reference'));
        $this->assertStringContainsString('συμμόρφωσης', data_get($el, 'fields.nc_description'));
        $this->assertStringContainsString('Διορθωτική', data_get($el, 'fields.ca_corrective_action'));
        $this->assertStringContainsString('المطابقة', data_get($ar, 'fields.nc_reference'));
        $this->assertStringContainsString('المطابقة', data_get($ar, 'fields.nc_description'));
        $this->assertStringContainsString('التصحيحي', data_get($ar, 'fields.ca_corrective_action'));
    }

    private function renderForm(string $locale): string
    {
        $this->app['blade.compiler']->component('dynamic-record-form', DynamicRecordForm::class);
        $module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $edition = IsoCatalogEdition::where('version_year', 2026)->firstOrFail();
        return Blade::render('<x-dynamic-record-form module_id="' . $module->id . '" edition_id="' . $edition->id . '" :record_id="null" :catalog_version_id="null" locale="' . $locale . '" />');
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

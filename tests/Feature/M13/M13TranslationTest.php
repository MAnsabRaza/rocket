<?php

namespace Tests\Feature\M13;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\IsoCatalog\Reports\ComplianceStatusReportService;
use App\User;
use App\View\Components\Flinkiso\DynamicRecordForm;
use Database\Seeders\M12\M12CatalogSeeder;
use Database\Seeders\M13\ValidationMessageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\AssertionFailedError;
use Tests\FlinkISOHelpers\GreekKeyChecksumCalculator;
use Tests\TestCase;

/** M13.4 Greek + Arabic help/validation translation. T1-T10. No app changes. */
class M13TranslationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string,string> */
    private array $englishValidation = [];
    /** @var list<string> */
    private array $validationKeys = [];
    /** @var list<string> */
    private array $helpKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $en = require base_path('lang/en/flinkiso.php');
        $this->englishValidation = array_map('strval', $en['validation']);
        $this->validationKeys = ValidationMessageSeeder::VALIDATION_KEYS;
        $this->helpKeys = \Database\Seeders\M13\HelpTextSeeder::TECHNICAL_KEYS;
    }

    /** T1 Greek help coverage. */
    public function testT1GreekHelpCoverage(): void { $this->assertCoverage('el', 'help', $this->helpKeys); }
    /** T2 Arabic help coverage. */
    public function testT2ArabicHelpCoverage(): void { $this->assertCoverage('ar', 'help', $this->helpKeys); }
    /** T3 Greek validation coverage. */
    public function testT3GreekValidationCoverage(): void { $this->assertCoverage('el', 'validation', $this->validationKeys); }
    /** T4 Arabic validation coverage. */
    public function testT4ArabicValidationCoverage(): void { $this->assertCoverage('ar', 'validation', $this->validationKeys); }

    /** T5 existing Greek pre-M12 255 keys unchanged. */
    public function testT5ExistingGreekRegression(): void
    {
        $baseline = json_decode((string) file_get_contents(base_path('tests/fixtures/flinkiso_m11_greek_baseline.json')), true);
        $entries = GreekKeyChecksumCalculator::snapshot()['entries'];
        $reserved = array_fill_keys($this->manifest(), true);

        // M13.4 additions are excluded from the pre-M12 regression set.
        $extra = [
            'flinkiso.validation.min_max','flinkiso.validation.percentage',
            'flinkiso.validation.currency','flinkiso.validation.phone','flinkiso.validation.url','flinkiso.validation.max_length_255',
        ];
        foreach ($extra as $key) { $reserved[$key] = true; }

        $existing = array_diff_key($entries, $reserved);
        ksort($existing, SORT_STRING);
        $this->assertCount($baseline['key_count'], $existing);
        $this->assertSame($baseline['sha256'], hash('sha256', json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
    }

    /** T6 no raw keys in rendered forms/reports. */
    public function testT6NoRawKeys(): void
    {
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        foreach (['el','ar'] as $locale) {
            app()->setLocale($locale);
            $html = $this->renderForm($locale);
            foreach (['flinkiso.fields.','flinkiso.help.','flinkiso.lookups.','flinkiso.validation.','flinkiso.'] as $raw) {
                $this->assertStringNotContainsString($raw, $html, $locale);
            }
            $payload = app(ComplianceStatusReportService::class)->build($this->admin());
            $this->assertStringNotContainsString('flinkiso.', $payload['title'], $locale);
            foreach ($payload['column_labels'] as $column => $label) $this->assertStringNotContainsString('flinkiso.', $label, $locale.':'.$column);
        }
    }

    /** T7 RTL Arabic. */
    public function testT7RtlRendering(): void
    {
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        app()->setLocale('ar');
        $html = $this->renderForm('ar');
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringNotContainsString('flinkiso.', $html);
    }

    /** T8 LTR Greek + English. */
    public function testT8LtrRendering(): void
    {
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        foreach (['el','en'] as $locale) {
            app()->setLocale($locale);
            $html = $this->renderForm($locale);
            $this->assertStringContainsString('dir="ltr"', $html, $locale);
            $this->assertStringNotContainsString('dir="rtl"', $html, $locale);
        }
    }

    /** T9 placeholder preservation. */
    public function testT9PlaceholderPreservation(): void
    {
        $el = require base_path('lang/el/flinkiso.php');
        $ar = require base_path('lang/ar/flinkiso.php');
        $placeholders = ['field','max','min','format','lookup_set','reference_field','reference_date','allowed_mime','max_size_mb','max_files','allowed_roles','schema_ref','schema_version','error','expected','actual','rule_id','reason_min_length','scale','precision','condition','today','timezone','depends_on','target','scope'];
        foreach ($this->validationKeys as $key) {
            $en = $this->englishValidation[$key];
            $need = [];
            if (preg_match_all('/:[a-z_]+/', $en, $m)) $need = array_map(fn ($x) => substr($x,1), $m[0]);
            foreach ($need as $ph) {
                $this->assertStringContainsString(':'.$ph, $el['validation'][$key], "el $key :$ph");
                $this->assertStringContainsString(':'.$ph, $ar['validation'][$key], "ar $key :$ph");
            }
            // no renamed/unknown placeholders injected
            if (preg_match_all('/:[a-z_]+/', $el['validation'][$key], $m2)) foreach ($m2[0] as $x) $this->assertContains(substr($x,1), $placeholders + $need ? array_merge($placeholders,$need) : $placeholders, $key);
        }
    }

    /** T10 ISO terminology consistency. Spot check 10. */
    public function testT10IsoTerminologyConsistency(): void
    {
        $el = require base_path('lang/el/flinkiso.php'); $ar = require base_path('lang/ar/flinkiso.php');
        // field + help surfaces
        $this->assertStringContainsString('συμμόρφωση', data_get($el, 'fields.nc_description', '').' '.data_get($el, 'help.nc_description', ''), 'el nc');
        $this->assertStringContainsString('المطابقة', data_get($ar, 'fields.nc_description', '').' '.data_get($ar, 'help.nc_description', ''), 'ar nc');
        $this->assertStringContainsString('Διορθωτική', data_get($el, 'fields.ca_corrective_action', '').' '.data_get($el, 'help.ca_corrective_action', ''), 'el capa');
        $this->assertStringContainsString('التصحيحي', data_get($ar, 'fields.ca_corrective_action', '').' '.data_get($ar, 'help.ca_corrective_action', ''), 'ar capa');
        $this->assertMatchesRegularExpression('/Κίνδυνος|κίνδυνου|κίνδυνος|κινδύνου|κινδύνος/u', data_get($el, 'fields.common_risk_level', '').' '.data_get($el, 'help.common_risk_level', ''), 'el risk');
        $this->assertMatchesRegularExpression('/مخاطرة|مستوى المخاطر/u', data_get($ar, 'fields.common_risk_level', '').' '.data_get($ar, 'help.common_risk_level', ''), 'ar risk');
        $this->assertMatchesRegularExpression('/Βαθμονόμηση|βαθμονόμηση/u', data_get($el, 'fields.mon_calibration_date', '').' '.data_get($el, 'help.mon_calibration_date', ''), 'el calibration');
        $this->assertStringContainsString('معايرة', data_get($ar, 'fields.mon_calibration_date', '').' '.data_get($ar, 'help.mon_calibration_date', ''), 'ar calibration');
        $this->assertMatchesRegularExpression('/Ικανότητα|επάρκεια/u', data_get($el, 'fields.comp_required_competence', '').' '.data_get($el, 'help.comp_required_competence', ''), 'el competence');
        $this->assertStringContainsString('كفاءة', data_get($ar, 'fields.comp_required_competence', '').' '.data_get($ar, 'help.comp_required_competence', ''), 'ar competence');
        $this->assertMatchesRegularExpression('/Ανασκόπηση\s+Διοίκησης|ανασκόπησης\s+διοίκησης/u', data_get($el, 'fields.mgmt_review_date', '').' '.data_get($el, 'help.mgmt_review_date', ''), 'el mgmt review');
        $this->assertStringContainsString('مراجعة الإدارة', data_get($ar, 'fields.mgmt_review_date', '').' '.data_get($ar, 'help.mgmt_review_date', ''), 'ar mgmt review');
        // validation terminology
        $this->assertMatchesRegularExpression('/[Μμ]η\s+συμμόρφωση/u', json_encode($el, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('عدم المطابقة', json_encode($ar, JSON_UNESCAPED_UNICODE));
    }

    /** T11 every required v1.4.2 manifest key is present in Greek and Arabic without English fallback. */
    public function testT11AllRequiredManifestKeysHaveStrictLocaleTranslations(): void
    {
        $rows = $this->requiredManifestRows();
        $this->assertCount(435, $rows, 'The approved v1.4.2 manifest must contain 435 required keys.');

        $english = [
            'flinkiso' => require base_path('lang/en/flinkiso.php'),
            'iso_content' => require base_path('lang/en/iso_content.php'),
        ];
        $locales = [];
        foreach (['el', 'ar'] as $locale) {
            $locales[$locale] = [
                'flinkiso' => require base_path("lang/$locale/flinkiso.php"),
                'iso_content' => require base_path("lang/$locale/iso_content.php"),
            ];
        }

        foreach ($rows as $row) {
            [$namespace, $path] = explode('.', $row['key'], 2);
            $englishValue = $this->nestedValue($english[$namespace] ?? [], $path);
            $this->assertIsString($englishValue, "English source missing for {$row['key']}");

            foreach (['el', 'ar'] as $locale) {
                $localeValue = $this->nestedValue($locales[$locale][$namespace] ?? [], $path);
                $this->assertLocalizedValue($englishValue, $localeValue, "$locale {$row['key']}");
            }
        }
    }

    /** T12 a missing raw locale entry fails the same assertion used by complete manifest coverage. */
    public function testT12MissingTranslationCannotPassThroughEnglishFallback(): void
    {
        $greek = require base_path('lang/el/flinkiso.php');
        unset($greek['validation']['calculated_value']); // Simulate removal from the locale file.
        $missingGreekValue = $greek['validation']['calculated_value'] ?? null;

        $this->expectException(AssertionFailedError::class);
        $this->assertLocalizedValue(
            $this->englishValidation['calculated_value'],
            $missingGreekValue,
            'el flinkiso.validation.calculated_value must fail when absent'
        );
    }

    /** T13 the approved Greek VR-028 wording is present and distinct from English. */
    public function testT13GreekCalculatedValueTranslation(): void
    {
        $el = require base_path('lang/el/flinkiso.php');
        $value = $el['validation']['calculated_value'] ?? null;
        $this->assertLocalizedValue($this->englishValidation['calculated_value'], $value, 'el flinkiso.validation.calculated_value');
        $this->assertSame('Η τιμή του :field πρέπει να ισούται με τον υπολογισμό του διακομιστή (:expected). Παρείχατε :actual. Κανόνας :rule_id.', $value);
    }

    /** T14 the approved Arabic VR-028 wording is present and distinct from English. */
    public function testT14ArabicCalculatedValueTranslation(): void
    {
        $ar = require base_path('lang/ar/flinkiso.php');
        $value = $ar['validation']['calculated_value'] ?? null;
        $this->assertLocalizedValue($this->englishValidation['calculated_value'], $value, 'ar flinkiso.validation.calculated_value');
        $this->assertSame('يجب أن تساوي قيمة :field الحساب الذي أجراه الخادم (:expected). لقد أدخلت :actual. القاعدة :rule_id.', $value);
    }

    /** T15 the test is pinned to the approved manifest version and its frozen row counts. */
    public function testT15ApprovedManifestVersionAndCounts(): void
    {
        $this->assertFileExists(base_path('docs/M11_Greek_Coverage_Manifest_v1.4.2.csv'));
        $rows = $this->manifestRows();
        $this->assertCount(446, $rows, 'The v1.4.2 manifest must contain 446 rows.');
        $this->assertCount(435, array_filter($rows, fn (array $row) => ($row['status'] ?? '') === 'required_before_M12'));
    }

    /** T16 VR-028 is one of the 435 required keys in the approved manifest. */
    public function testT16CalculatedValueIsRequiredByApprovedManifest(): void
    {
        $matches = array_values(array_filter(
            $this->manifestRows(),
            fn (array $row) => ($row['key'] ?? '') === 'flinkiso.validation.calculated_value'
        ));
        $this->assertCount(1, $matches);
        $this->assertSame('required_before_M12', $matches[0]['status']);
        $this->assertSame('flinkiso.validation', $matches[0]['namespace']);
    }

    /** T17 all three VR-028 messages preserve exactly the four required placeholders. */
    public function testT17CalculatedValuePlaceholderSet(): void
    {
        $expected = ['actual', 'expected', 'field', 'rule_id'];
        foreach (['en', 'el', 'ar'] as $locale) {
            $tree = require base_path("lang/$locale/flinkiso.php");
            preg_match_all('/:[a-z_]+/', $tree['validation']['calculated_value'] ?? '', $matches);
            $placeholders = array_map(fn (string $placeholder) => substr($placeholder, 1), $matches[0]);
            sort($placeholders);
            $this->assertSame($expected, $placeholders, "$locale VR-028 placeholders");
        }
    }

    /** @param list<string> $keys */
    private function assertCoverage(string $locale, string $namespace, array $keys): void
    {
        $tree = require base_path("lang/$locale/flinkiso.php");
        $this->assertCount(count($keys), $tree[$namespace] ?? []);
        foreach ($keys as $key) {
            $value = $tree[$namespace][$key] ?? null;
            $this->assertIsString($value, "$locale $namespace.$key");
            $this->assertNotSame('', trim($value), "$locale $namespace.$key");
        }
    }

    private function assertLocalizedValue($englishValue, $localeValue, string $message): void
    {
        $this->assertIsString($localeValue, "$message is missing from the raw locale file");
        $this->assertNotSame('', trim($localeValue), "$message is empty");
        $this->assertNotEquals($englishValue, $localeValue, "$message must not be concealed by English fallback");
    }

    /** @return list<array<string,string>> */
    private function requiredManifestRows(): array
    {
        return array_values(array_filter(
            $this->manifestRows(),
            fn (array $row) => ($row['status'] ?? '') === 'required_before_M12'
        ));
    }

    /** @return list<array<string,string>> */
    private function manifestRows(): array
    {
        $path = base_path('docs/M11_Greek_Coverage_Manifest_v1.4.2.csv');
        $handle = fopen($path, 'rb');
        $this->assertNotFalse($handle, 'Unable to open approved v1.4.2 Greek coverage manifest.');
        $headers = fgetcsv($handle);
        $this->assertIsArray($headers);
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $required = [];
        while (($values = fgetcsv($handle)) !== false) {
            $this->assertCount(count($headers), $values, 'Malformed row in approved v1.4.2 manifest.');
            $row = array_combine($headers, $values);
            $required[] = $row;
        }
        fclose($handle);

        return $required;
    }

    /** Resolve a raw dotted locale key without invoking Laravel's locale fallback. */
    private function nestedValue(array $tree, string $path)
    {
        foreach (explode('.', $path) as $segment) {
            if (!is_array($tree) || !array_key_exists($segment, $tree)) {
                return null;
            }
            $tree = $tree[$segment];
        }

        return $tree;
    }

    /** @return list<string> */
    private function manifest(): array
    {
        $keys = []; $handle = fopen(base_path('docs/M11_Greek_Coverage_Manifest_v1.4.2.csv'), 'rb');
        $headers = fgetcsv($handle); $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            if (($row['status'] ?? '') === 'required_before_M12' && trim((string)($row['el'] ?? '')) === '' && str_starts_with((string)$row['key'], 'flinkiso.')) $keys[] = (string)$row['key'];
        }
        fclose($handle); return $keys;
    }

    private function renderForm(string $locale): string
    {
        $this->app['blade.compiler']->component('dynamic-record-form', DynamicRecordForm::class);
        $module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $edition = IsoCatalogEdition::where('version_year', 2026)->firstOrFail();
        return Blade::render('<x-dynamic-record-form module_id="'.$module->id.'" edition_id="'.$edition->id.'" :record_id="null" :catalog_version_id="null" locale="'.$locale.'" />');
    }

    private function admin(): User
    {
        User::whereKey(1)->orWhere('email', 'admin@example.test')->delete();
        $user = User::forceCreate(['id'=>1,'full_name'=>'Admin','role_name'=>'admin','role_id'=>1,'email'=>'admin@example.test','password'=>'x','status'=>'active','created_at'=>time()]);
        Gate::define('admin_iso_records_export', fn ($u) => (int)$u->id === 1);
        Gate::define('admin_iso_records_list', fn ($u) => (int)$u->id === 1);
        return $user;
    }
}

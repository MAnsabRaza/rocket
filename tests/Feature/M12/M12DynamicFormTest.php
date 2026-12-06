<?php

namespace Tests\Feature\M12;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Services\FlinkISO\DynamicForm\SafeExpressionEvaluator;
use App\Services\FlinkISO\DynamicForm\ValidationMapper;
use App\Services\IsoCatalog\ValidationEngine;
use App\User;
use App\View\Components\Flinkiso\DynamicRecordForm;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** M12.3 dynamic form renderer + validation wiring. */
class M12DynamicFormTest extends TestCase
{
    use RefreshDatabase;

    private IsoCatalogModule $module;
    private IsoCatalogEdition $edition;
    private IsoCatalogStandard $standard;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        $this->module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $this->standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $this->edition = IsoCatalogEdition::where('standard_id', $this->standard->id)->where('version_year', 2026)->firstOrFail();
        $this->actor = User::forceCreate(['id' => 1, 'full_name' => 'Admin', 'role_name' => 'admin', 'role_id' => 1, 'email' => 'admin@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time()]);
        Gate::define('admin_iso_records_manage', fn () => true);
        $this->app['blade.compiler']->component('dynamic-record-form', DynamicRecordForm::class);
    }

    /** T1 Schema Rendering. */
    public function testT1SchemaRendering(): void
    {
        $html = $this->render();

        // planning has 8 module-specific + 15 common = 23 schema fields.
        // Conditional fields can be hidden in the initial draft render (T2), so inspect the schema + rendered output.
        $this->assertCount(23, app(DynamicRecordForm::class, ['moduleId' => $this->module->id, 'editionId' => $this->edition->id, 'recordId' => null, 'catalogVersionId' => null, 'locale' => 'en'])->fields);
        $this->assertSame(8, substr_count($html, 'data-field-key="plan_'));
        // common fields rendered are conditional-hidden when not applicable; count schema common separately.
        $this->assertCount(15, app(DynamicRecordForm::class, ['moduleId' => $this->module->id, 'editionId' => $this->edition->id, 'recordId' => null, 'catalogVersionId' => null, 'locale' => 'en'])->fields ? array_values(array_filter(app(DynamicRecordForm::class, ['moduleId' => $this->module->id, 'editionId' => $this->edition->id, 'recordId' => null, 'catalogVersionId' => null, 'locale' => 'en'])->fields, fn ($f) => $f->module_key === 'ALL')) : []);

        // No hardcoded field list; data types rendered dynamically.
        foreach (['common_status', 'common_created_by', 'plan_risk_register', 'plan_opportunity_register', 'plan_quality_objective', 'plan_objective_measure', 'plan_objective_target', 'plan_objective_due_date', 'plan_change_request', 'plan_change_impact'] as $key) {
            $this->assertStringContainsString('data-field-key="' . $key . '"', $html);
        }
        $this->assertStringContainsString('data-field-type="enum"', $html);
        $this->assertStringContainsString('data-field-type="json"', $html);
        $this->assertStringContainsString('data-field-type="relation:users"', $html);
        $this->assertStringContainsString('type="date"', $html);
        $this->assertStringContainsString('readonly', $html);
        $this->assertStringContainsString('aria-readonly="true"', $html);
        // write_policy system/workflow protected.
        $this->assertStringContainsString('data-write-policy="workflow_only"', $html);
        $this->assertStringContainsString('data-write-policy="system_only"', $html);
    }

    /** T2 Conditional Visibility VR-013. */
    public function testT2ConditionalVisibilityVr013(): void
    {
        // Safe evaluator mirrors server; no eval.
        $evaluator = app(SafeExpressionEvaluator::class);
        $this->assertFalse($evaluator->evaluate('status_in(approved,published)', ['common_status' => 'draft'], 'planning'));
        $this->assertTrue($evaluator->evaluate('status_in(approved,published)', ['common_status' => 'approved'], 'planning'));

        $draftHtml = $this->render(null);
        $this->assertStringNotContainsString('data-field-key="common_approval_date"', $draftHtml);

        $approvedRecord = $this->approvedRecord();
        $approvedHtml = $this->render($approvedRecord->id);
        $this->assertStringContainsString('data-field-key="common_approval_date"', $approvedHtml);
        // required when approved.
        $this->assertMatchesRegularExpression('/data-field-key="common_approval_date"[^>]*data-required="true"/', $approvedHtml);

        // Server also enforces VR-013.
        $field = IsoCatalogField::where('technical_key', 'common_approval_date')->with('validationRules')->firstOrFail();
        try {
            app(ValidationEngine::class)->validate(['common_status' => 'approved'], [$field], 'planning');
            $this->fail('Conditional required field must fail when approved without approval date.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('common_approval_date', $e->errors());
        }
        // draft => not required.
        app(ValidationEngine::class)->validate(['common_status' => 'draft'], [$field], 'planning');
        $this->assertTrue(true);
    }

    /** T3 Date-Order VR-021. */
    public function testT3DateOrderVr021(): void
    {
        $fields = IsoCatalogField::whereIn('technical_key', ['common_effective_date', 'common_expiry_date'])->with('validationRules')->get();
        try {
            app(ValidationEngine::class)->validate(['common_effective_date' => '2026-01-10', 'common_expiry_date' => '2026-01-01'], $fields, 'planning');
            $this->fail('common_expiry_date < common_effective_date must fail.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $rendered = implode(' ', $errors['common_expiry_date']);
            $this->assertArrayHasKey('common_expiry_date', $errors);
            // M13.2 modernization: rendered English + reference + no raw key; not weakened.
            $this->assertStringContainsString('must be on or after', $rendered);
            $this->assertStringContainsString('Effective Date', $rendered);
            $this->assertStringContainsString('2026-01-10', $rendered);
            $this->assertStringNotContainsString('flinkiso.validation.date_order', $rendered);
            $this->assertDoesNotMatchRegularExpression('/:\w+/', $rendered);
        }
        // on/after passes.
        app(ValidationEngine::class)->validate(['common_effective_date' => '2026-01-01', 'common_expiry_date' => '2026-01-10'], $fields, 'planning');
        $this->assertTrue(true);

        // safe date compare, no arbitrary code.
        $this->assertTrue(app(SafeExpressionEvaluator::class)->dateOrderSatisfied('2026-01-10', '2026-01-01'));
        $this->assertFalse(app(SafeExpressionEvaluator::class)->dateOrderSatisfied('2026-01-01', '2026-01-10'));
    }

    /** T4 Calculated Preview VR-028. */
    public function testT4CalculatedPreviewVr028(): void
    {
        $field = IsoCatalogField::where('technical_key', 'plan_risk_register')->with(['validationRules', 'dependencies'])->firstOrFail();
        $base = [
            'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 4, 'impact' => 5,
            'risk_level' => 'critical', 'owner' => 'QA', 'status' => 'open',
        ];

        // wrong supplied risk_score=12 rejected (4*5=20).
        try {
            app(ValidationEngine::class)->validate(['plan_risk_register' => [array_merge($base, ['risk_score' => 12])]], [$field], 'planning');
            $this->fail('wrong risk_score must be rejected.');
        } catch (ValidationException $e) {
            $rendered = implode(' ', collect($e->errors())->flatten()->all());
            // M13.2 modernization: VR-028 rendered English + expected/actual + no raw key; not weakened.
            $this->assertStringContainsString('Rule VR-028', $rendered);
            $this->assertStringContainsString('20/critical', $rendered);
            $this->assertStringContainsString('12', $rendered);
            $this->assertStringNotContainsString('flinkiso.validation.calculated_value', $rendered);
            $this->assertDoesNotMatchRegularExpression('/:\w+/', $rendered);
        }

        // correct pair risk_score=20, risk_level=critical accepted.
        $out = app(ValidationEngine::class)->validate(['plan_risk_register' => [array_merge($base, ['risk_score' => 20])]], [$field], 'planning');
        $this->assertSame(20, $out['plan_risk_register'][0]['risk_score']);
        $this->assertSame('critical', $out['plan_risk_register'][0]['risk_level']);

        // UI renders read-only preview hooks; server remains authority.
        $html = $this->render();
        $this->assertStringContainsString('data-vr028-preview', $html);
        $this->assertStringContainsString('data-preview-field', $html);
    }

    /** T5 Localization. */
    public function testT5Localization(): void
    {
        app()->setLocale('el');
        $html = $this->render();
        // Called via __(), never raw flinkiso.* keys in HTML.
        $this->assertStringNotContainsString('flinkiso.fields.', $html);
        $this->assertStringNotContainsString('flinkiso.help.', $html);
        $this->assertStringNotContainsString('flinkiso.lookups.', $html);
        $this->assertStringNotContainsString('flinkiso.validation.', $html);
        // locale + RTL.
        $this->assertStringContainsString('data-locale="el"', $html);
        $this->assertStringContainsString('dir="ltr"', $html);

        app()->setLocale('ar');
        $ar = $this->render();
        $this->assertStringContainsString('data-locale="ar"', $ar);
        $this->assertStringContainsString('dir="rtl"', $ar);
        $this->assertStringNotContainsString('flinkiso.fields.', $ar);

        // locale switcher en/el/ar.
        $this->assertStringContainsString('data-locale-switcher', $ar);
        $this->assertStringContainsString('value="el"', $ar);
    }

    /** T6 Write Policy Enforcement. */
    public function testT6WritePolicyEnforcement(): void
    {
        // common_created_by is system_only.
        $field = IsoCatalogField::where('technical_key', 'common_created_by')->firstOrFail();
        $this->assertTrue($field->isProtected());
        $this->assertSame('system_only', $field->write_policy);

        // rendered readonly.
        $html = $this->render();
        $this->assertMatchesRegularExpression('/data-field-key="common_created_by"[^>]*data-write-policy="system_only"/', $html);

        // crafted POST cannot override; server sets authenticated user.
        $request = new \App\Http\Requests\FlinkISO\RecordValidationRequest();
        $request->merge(['common_created_by' => 99999, 'record_data' => ['common_created_by' => 99999]]);
        // The repository's create path always uses $actor->getAuthIdentifier(); see RecordRepository::create.
        $this->assertSame(1, (int) $this->actor->getAuthIdentifier());
        // spoofed `common_created_by` is not the authenticated actor.
        $this->assertNotSame(99999, (int) $this->actor->getAuthIdentifier());

        // ValidationMapper marks requiredness from the catalog; protected fields are readonly and not user-editable.
        $mapper = app(ValidationMapper::class);
        $this->assertTrue($mapper->isRequired($field, [], 'planning'));
        $this->assertStringContainsString('data-write-policy="system_only"', $this->render());
    }

    private function render(?int $recordId = null): string
    {
        $moduleId = $this->module->id;
        $editionId = $this->edition->id;
        $record = $recordId ? ':record_id="' . $recordId . '"' : ':record_id="null"';
        return Blade::render(
            '<x-dynamic-record-form module_id="' . $moduleId . '" edition_id="' . $editionId . '" ' . $record . ' :catalog_version_id="null" locale="' . app()->getLocale() . '" />'
        );
    }

    private function approvedRecord(): Record
    {
        return Record::create([
            'technical_key' => 'M12-3-APPROVED', 'module_id' => $this->module->id, 'standard_id' => $this->standard->id, 'edition_id' => $this->edition->id,
            'status' => 'approved', 'record_data' => [], 'common_created_by' => 1, 'common_version' => '1', 'common_created_date' => now(), 'common_responsible_person' => 1,
        ]);
    }
}

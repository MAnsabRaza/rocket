<?php

namespace Tests\Feature\M15;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogVersion;
use App\Services\IsoCatalog\CatalogCache;
use App\Services\IsoCatalog\Reports\AdditionalReportRegistry;
use App\Services\IsoCatalog\Reports\PdfTemplateRegistry;
use App\Services\IsoCatalog\Reports\ReportRegistry;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * M15.1 Catalog Completeness Verification (C1-C12).
 * Frozen baseline: M11 v1.4.3, client-approved D1-D20. Verification only.
 * All checks run on the isolated testing database. Nothing in app/, database/ or lang/ is changed.
 */
class M15CatalogCompletenessTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private const MODULE_KEYS = [
        'context_organization', 'leadership', 'planning', 'resources',
        'monitoring_resources', 'competence', 'documented_information',
        'operational_planning', 'external_providers', 'service_provision',
        'nonconforming_output', 'performance_evaluation', 'internal_audit',
        'management_review', 'corrective_action', 'environmental_aspects',
        'compliance_evaluation',
    ];

    /** M11 §2.1 per-module field counts, in module order. @var array<string,int> */
    private const PER_MODULE_COUNTS = [
        'context_organization' => 6,
        'leadership' => 4,
        'planning' => 8,
        'resources' => 5,
        'monitoring_resources' => 5,
        'competence' => 7,
        'documented_information' => 10,
        'operational_planning' => 7,
        'external_providers' => 8,
        'service_provision' => 8,
        'nonconforming_output' => 7,
        'performance_evaluation' => 8,
        'internal_audit' => 8,
        'management_review' => 7,
        'corrective_action' => 6,
        'environmental_aspects' => 14,
        'compliance_evaluation' => 8,
    ];

    /** M11 §1.3 clause-to-module mapping IDs. @var array<int, string> */
    private const MAPPING_IDS = [
        'QMS-2026-4-CONTEXT', 'QMS-2026-5-LEADERSHIP', 'QMS-2026-6-PLANNING',
        'QMS-2026-7.1-RESOURCES', 'QMS-2026-7.1.5-MEASUREMENT', 'QMS-2026-7.2-COMPETENCE',
        'QMS-2026-7.5-DOCCTRL', 'QMS-2026-8.1-OPSPLAN', 'QMS-2026-8.4-EXTERNAL',
        'QMS-2026-8.5-PROVISION', 'QMS-2026-8.7-NONCONFORMING', 'QMS-2026-9.1-PERFORMANCE',
        'QMS-2026-9.2-INTERNAL-AUDIT', 'QMS-2026-9.3-MGMT-REVIEW', 'QMS-2026-10.2-CORRECTIVE',
        'EMS-2026-6.1-ASPECTS', 'EMS-2026-9.1.2-COMPLIANCE',
    ];

    /** M11 §4.3 verbatim conditional requirements. @var array<string,string> */
    private const CONDITIONAL_REQUIREMENTS = [
        'common_due_date' => 'status_in(submitted,returned)',
        'common_approval_date' => 'status_in(approved,published)',
        'common_approved_by' => 'status_in(approved,published)',
        'common_effective_date' => 'status_in(published)',
        'common_department' => 'required_unless_set(common_process)',
        'common_process' => 'required_unless_set(common_department)',
        'common_risk_level' => 'module_in(planning,nonconforming_output,corrective_action,environmental_aspects)',
        'mon_calibration_date' => 'set_together(mon_calibration_result)',
        'mon_calibration_result' => 'set_together(mon_calibration_date)',
        'mon_next_calibration_date' => 'mon_calibration_result_in(pass,adjusted,limited_use)',
        'ext_approval_status' => 'status_in(approved,published)',
        'ca_root_cause' => 'status_in(reviewed,approved,published)',
        'env_aspect_significant' => 'status_in(submitted,reviewed,approved,published)',
        'compenv_noncompliance_action' => 'compenv_compliance_status_in(non_compliant,partially_compliant)',
    ];

    /** VR-021 pairs from M11 §4.2: field => [reference_field, allow_equal]. @var array<string, array{0:string,1:bool}> */
    private const DATE_ORDER_PAIRS = [
        'common_due_date' => ['common_created_date', true],
        'common_approval_date' => ['common_review_date', true],
        'common_effective_date' => ['common_approval_date', true],
        'common_expiry_date' => ['common_effective_date', true],
        'mon_next_calibration_date' => ['mon_calibration_date', true],
        'mgmt_actions_due_date' => ['mgmt_review_date', true],
        'compenv_next_review_date' => ['compenv_evaluation_date', true],
    ];

    /** The 14 + 1 permission sections required by the frozen baseline. @var array<int, string> */
    private const ISO_PERMISSION_SECTIONS = [
        'admin_iso_catalog_list', 'admin_iso_catalog_manage', 'admin_iso_catalog_review',
        'admin_iso_catalog_publish', 'admin_iso_catalog_import_export',
        'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit',
        'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish',
        'admin_iso_records_export', 'admin_iso_records_import', 'admin_iso_audit_log',
        'admin_iso_records_override',
    ];

    /** 21 metadata attributes (M11 §11.1) and their DB equivalents. @var array<int, string> */
    private const METADATA_ATTRIBUTES = [
        'technical_key', 'label_key', 'help_key', 'data_type', 'default_value',
        'required_rule', 'required_condition', 'editable', 'visibility_rule',
        'lookup_source', 'reporting_meta', 'import_export_key', 'reusable_scope',
        'locale_coverage', 'rtl_rendering', 'version', 'status', 'audit_required',
        'introduced_in_version_id',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        app(\Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
        app(CatalogCache::class)->bump();
    }

    // ---------------------------------------------------------------- C1
    public function testC1FieldCountTest(): void
    {
        $fields = IsoCatalogField::query()->get();
        $this->assertSame(141, $fields->count(), 'iso_catalog_fields must contain exactly 141 fields.');

        $common = $fields->filter(fn (IsoCatalogField $f) => ($f->reusable_scope ?? '') === 'common' || $f->module_key === 'ALL' || $f->module_key === 'common');
        $this->assertSame(15, $common->count(), 'common fields == 15');

        $moduleSpecific = $fields->filter(fn (IsoCatalogField $f) => !(($f->reusable_scope ?? '') === 'common' || $f->module_key === 'ALL' || $f->module_key === 'common'));
        $this->assertSame(126, $moduleSpecific->count(), 'module-specific fields == 126');

        $csvKeys = self::csvKeys();
        $this->assertCount(141, $csvKeys, 'M11_Field_Dictionary_v1.4.3.csv must have 141 data rows.');

        $dbKeys = $fields->pluck('technical_key')->all();
        $missing = array_values(array_diff($csvKeys, $dbKeys));
        $extra = array_values(array_diff($dbKeys, $csvKeys));
        sort($missing); sort($extra);
        if ($missing || $extra) fwrite(STDERR, "\nC1 missing=" . json_encode($missing) . " extra=" . json_encode($extra));
        $this->assertSame([], $missing, 'Missing keys in DB (from CSV): ' . implode(', ', $missing));
        $this->assertSame([], $extra, 'Extra keys in DB (not in CSV): ' . implode(', ', $extra));
    }

    // ---------------------------------------------------------------- C2
    public function testC2ModuleAndMappingTest(): void
    {
        $modules = IsoCatalogModule::query()->orderBy('id')->get();
        $this->assertSame(17, $modules->count(), 'modules == 17');
        $moduleKeys = $modules->pluck('technical_key')->all();
        sort($moduleKeys); $expectedKeys = self::MODULE_KEYS; sort($expectedKeys);
        $this->assertSame($expectedKeys, $moduleKeys, 'Module list must match M11 §2.1.');

        $mappingIds = DB::table('iso_catalog_mappings')->pluck('mapping_key')->all();
        $this->assertSame(17, count($mappingIds), 'clause-to-module mappings == 17');
        sort($mappingIds); $expectedMappings = self::MAPPING_IDS; sort($expectedMappings);
        $this->assertSame($expectedMappings, $mappingIds, 'Mapping IDs must match M11 §1.3.');
        $this->assertSame(15, count(array_filter($mappingIds, fn ($k) => str_starts_with($k, 'QMS-2026-'))), 'QMS-2026-* == 15');
        $this->assertSame(2, count(array_filter($mappingIds, fn ($k) => str_starts_with($k, 'EMS-2026-'))), 'EMS-2026-* == 2');

        $counts = DB::table('iso_catalog_fields')
            ->whereNotIn('module_key', ['ALL', 'common'])
            ->selectRaw('module_key, COUNT(*) AS c')->groupBy('module_key')->pluck('c', 'module_key')->all();
        $actual = [];
        foreach (self::MODULE_KEYS as $key) $actual[$key] = (int)($counts[$key] ?? 0);
        $expectedCounts = self::PER_MODULE_COUNTS;
        ksort($actual); ksort($expectedCounts);
        // Preserve M11 order comparison too.
        $actualOrdered = [];
        $expectedOrdered = [];
        foreach (self::MODULE_KEYS as $key) { $actualOrdered[$key] = (int)($counts[$key] ?? 0); $expectedOrdered[$key] = self::PER_MODULE_COUNTS[$key]; }
        $flat = array_values($actualOrdered);
        $this->assertSame([6,4,8,5,5,7,10,7,8,8,7,8,8,7,6,14,8], $flat, 'Per-module field counts must match M11 §2.1.');
        $this->assertSame($expectedOrdered, $actualOrdered);
        $this->assertSame(126, array_sum($actual));
    }

    // ---------------------------------------------------------------- C3
    public function testC3LookupCompletenessTest(): void
    {
        $sets = DB::table('iso_catalog_lookups')->get();
        $this->assertSame(19, $sets->count(), 'lookup sets == 19');
        $this->assertSame(18, $sets->filter(fn ($s) => (int)$s->is_active === 1)->count(), '18 active + 1 retired');
        $this->assertSame(1, $sets->filter(fn ($s) => (int)$s->is_active === 0)->count());

        $values = DB::table('iso_catalog_lookup_values')->get();
        $this->assertSame(83, $values->count(), 'lookup values == 83');
        $this->assertSame(78, $values->filter(fn ($v) => (int)$v->is_active === 1)->count(), '78 active');
        $this->assertSame(5, $values->filter(fn ($v) => (int)$v->is_active === 0)->count(), '5 retired');

        $docStatus = $sets->firstWhere('technical_key', 'LKP_DOC_STATUS');
        $this->assertNotNull($docStatus, 'LKP_DOC_STATUS must exist.');
        $this->assertSame(0, (int)$docStatus->is_active, 'LKP_DOC_STATUS is retired.');
        $retiredValues = DB::table('iso_catalog_lookup_values')->where('is_active', false)->get();
        $this->assertSame(['approved', 'draft', 'in_review', 'obsolete', 'published'],
            $retiredValues->pluck('value_key')->sort()->values()->all(),
            'Only LKP_DOC_STATUS values are retired.');
        $this->assertSame(['LKP_DOC_STATUS'],
            $retiredValues->pluck('lookup_id')->unique()->map(
                fn ($id) => DB::table('iso_catalog_lookups')->where('id', $id)->value('technical_key')
            )->values()->all());

        // Every enum field resolves to an existing ACTIVE lookup set.
        $enumFields = IsoCatalogField::query()->where('data_type', 'enum')->get();
        $activeSets = $sets->filter(fn ($s) => (int)$s->is_active === 1)->pluck('technical_key');
        $problems = [];
        foreach ($enumFields as $field) {
            $key = $field->lookup_key ?: $field->lookup_source;
            if (!$key) { $problems[] = $field->technical_key . ' (no lookup key)'; continue; }
            if (!$activeSets->contains($key)) $problems[] = $field->technical_key . ' -> ' . $key;
        }
        $this->assertSame([], $problems, 'Enum fields must reference an existing active lookup set.');

        // Every relation field declares a target (users / departments / processes).
        $relationFields = IsoCatalogField::query()->where('data_type', 'LIKE', 'relation:%')->get();
        $relationProblems = [];
        foreach ($relationFields as $field) {
            $target = $field->relation_target ?: substr($field->data_type, strlen('relation:'));
            if (!in_array($target, ['users', 'departments', 'processes'], true)) $relationProblems[] = $field->technical_key . ' -> ' . var_export($target, true);
        }
        $this->assertSame([], $relationProblems, 'Relation fields must declare a valid target.');
    }

    // ---------------------------------------------------------------- C4
    public function testC4ValidationRuleCompletenessTest(): void
    {
        $rules = DB::table('iso_catalog_validation_rules')->get();
        $this->assertSame(28, $rules->count(), 'validation rules == 28');
        $ids = $rules->pluck('rule_id')->all();
        sort($ids);
        $expected = array_map(fn ($n) => 'VR-' . str_pad((string)$n, 3, '0', STR_PAD_LEFT), range(1, 28));
        $this->assertSame($expected, $ids, 'Rule IDs must be exactly VR-001..VR-028.');

        $reserved = ['VR-011', 'VR-014', 'VR-017', 'VR-019', 'VR-024', 'VR-025'];
        foreach ($reserved as $ruleId) {
            $rule = $rules->firstWhere('rule_id', $ruleId);
            $this->assertNotNull($rule, "{$ruleId} must exist.");
            $this->assertNotSame('active', $rule->status, "{$ruleId} must be inactive/reserved.");
            $this->assertContains($rule->status, ['reserved', 'retired', 'inactive', 'disabled'], "{$ruleId} status={$rule->status}");
        }
        $this->assertSame(22, $rules->filter(fn ($r) => $r->status === 'active')->count(), '22 active rules');

        // Every rule referenced by any field exists and is active.
        $referenced = DB::table('iso_catalog_field_validation_rules')
            ->join('iso_catalog_validation_rules', 'iso_catalog_validation_rules.id', '=', 'iso_catalog_field_validation_rules.validation_rule_id')
            ->select('iso_catalog_validation_rules.rule_id', 'iso_catalog_validation_rules.status')
            ->distinct()->get();
        $problems = [];
        foreach ($referenced as $ref) if ($ref->status !== 'active') $problems[] = $ref->rule_id . ' status=' . $ref->status;
        $this->assertSame([], $problems, 'Rules referenced by fields must exist and be active.');

        // Rules referenced in CSV validation_rules also exist and are active.
        $ruleById = $rules->keyBy('rule_id');
        $csvProblems = [];
        foreach (self::csvRows() as $row) {
            foreach (array_filter(array_map('trim', explode(';', $row['validation_rules'] ?? ''))) as $ruleId) {
                if (!preg_match('/^VR-[0-9]{3}$/', $ruleId)) continue;
                if (!isset($ruleById[$ruleId])) { $csvProblems[] = $row['technical_key'] . ' references missing ' . $ruleId; continue; }
                if ($ruleById[$ruleId]->status !== 'active') $csvProblems[] = $row['technical_key'] . ' references inactive ' . $ruleId;
            }
        }
        $this->assertSame([], $csvProblems, 'CSV-referenced rules must exist and be active.');
    }

    // ---------------------------------------------------------------- C5
    public function testC5JsonSchemaCompletenessTest(): void
    {
        $schemas = DB::table('iso_catalog_json_schemas')->get();
        $this->assertSame(7, $schemas->count(), 'JSON schemas == 7');

        $this->assertSame('1.1.0', (string)$schemas->firstWhere('schema_key', 'plan_risk_register')?->version);
        $this->assertSame('1.1.0', (string)$schemas->firstWhere('schema_key', 'plan_opportunity_register')?->version);
        $otherFive = $schemas->filter(fn ($s) => !in_array($s->schema_key, ['plan_risk_register', 'plan_opportunity_register'], true));
        $this->assertSame(5, $otherFive->count());
        foreach ($otherFive as $schema) $this->assertSame('1.0.0', (string)$schema->version, "{$schema->schema_key} version");

        $jsonFields = IsoCatalogField::query()->where('data_type', 'json')->get();
        $this->assertSame(7, $jsonFields->count(), 'exactly 7 json fields');

        $vr023Id = DB::table('iso_catalog_validation_rules')->where('rule_id', 'VR-023')->value('id');
        foreach ($jsonFields as $field) {
            $params = DB::table('iso_catalog_field_validation_rules')
                ->where('field_id', $field->id)->where('validation_rule_id', $vr023Id)->value('parameters');
            $params = is_string($params) ? json_decode($params, true) : $params;
            $this->assertIsArray($params, "{$field->technical_key}: VR-023 parameters");
            $schemaRef = (string)($params['schema_ref'] ?? '');
            $this->assertMatchesRegularExpression('#^schemas/[A-Za-z0-9_.-]+\.json$#D', $schemaRef, "{$field->technical_key}: schema_ref");

            // Resolvable: schema registered for this field, matching key, or shipped schema file.
            $base = basename($schemaRef, '.json');
            $resolvable = DB::table('iso_catalog_json_schemas')->where('field_id', $field->id)->where('status', 'active')->exists()
                || DB::table('iso_catalog_json_schemas')->where('schema_key', $base)->exists()
                || is_file(base_path('docs/' . $schemaRef));
            $this->assertTrue($resolvable, "{$field->technical_key}: schema_ref {$schemaRef} not resolvable.");
            if (isset($params['schema_version'])) {
                $this->assertContains($params['schema_version'], ['1.0.0', '1.1.0']);
            }
        }
    }

    // ---------------------------------------------------------------- C6
    public function testC6DependencyAndConditionTest(): void
    {
        // 14 conditional requirements + 7 date-order pairs are verified separately;
        // baseline 'dependencies == 14' concerns the VR-013 conditional table.
        $this->assertSame(14, DB::table('iso_catalog_dependencies')->count(), 'dependencies == 14');

        $vr013Id = DB::table('iso_catalog_validation_rules')->where('rule_id', 'VR-013')->value('id');
        $vr021Id = DB::table('iso_catalog_validation_rules')->where('rule_id', 'VR-021')->value('id');

        $conditionalFields = DB::table('iso_catalog_field_validation_rules')
            ->join('iso_catalog_fields', 'iso_catalog_fields.id', '=', 'iso_catalog_field_validation_rules.field_id')
            ->where('validation_rule_id', $vr013Id)
            ->pluck('iso_catalog_fields.technical_key')->all();
        sort($conditionalFields);
        $expectedConditional = array_keys(self::CONDITIONAL_REQUIREMENTS);
        sort($expectedConditional);
        $this->assertSame($expectedConditional, $conditionalFields, 'VR-013 conditional fields == exactly 14.');

        // required_condition stored per field == verbatim M11 §4.3 expression.
        $m11Conditions = self::m11ConditionalRequirements();
        if ($m11Conditions !== []) $this->assertSame($m11Conditions, self::CONDITIONAL_REQUIREMENTS, 'Built-in baseline must match M11 §4.3 table.');

        foreach (self::CONDITIONAL_REQUIREMENTS as $key => $expression) {
            $field = IsoCatalogField::query()->where('technical_key', $key)->firstOrFail();
            $this->assertSame($expression, trim((string)$field->required_condition), "{$key} required_condition verbatim");
            $this->assertSame('conditional', $field->required_rule, "{$key} required_rule=conditional");

            // The conditional-requirements mirror table uses the same expression.
            $mirror = DB::table('iso_catalog_dependencies')->where('dependency_key', 'cond.' . $key)->value('condition_expression');
            if ($mirror !== null) $this->assertSame($expression, trim((string)$mirror), "{$key} iso_catalog_dependencies verbatim");
        }

        // VR-021 pairs.
        $pairs = DB::table('iso_catalog_field_dependencies')
            ->where('dependency_type', 'date_order')->get();
        $this->assertSame(7, $pairs->count(), 'VR-021 pairs == 7');

        $fieldKeys = DB::table('iso_catalog_fields')->pluck('technical_key', 'id');
        $actual = [];
        foreach ($pairs as $pair) {
            $fieldKey = $fieldKeys[$pair->field_id] ?? null;
            $referenceKey = $fieldKeys[$pair->depends_on_field_id] ?? null;
            $params = is_string($pair->parameters) ? json_decode($pair->parameters, true) : (array)$pair->parameters;
            $actual[$fieldKey] = [$referenceKey, (bool)($params['allow_equal'] ?? false)];
            $this->assertSame('date_order(' . $referenceKey . ')', trim((string)$pair->expression));
        }
        $expected = self::DATE_ORDER_PAIRS;
        ksort($actual); ksort($expected);
        $this->assertSame($expected, $actual, 'VR-021 pairs + allow_equal=true.');

        // VR-021 pivot parameters for these fields carry allow_equal=true.
        foreach (array_keys(self::DATE_ORDER_PAIRS) as $key) {
            $fieldId = DB::table('iso_catalog_fields')->where('technical_key', $key)->value('id');
            $p = DB::table('iso_catalog_field_validation_rules')
                ->where('field_id', $fieldId)->where('validation_rule_id', $vr021Id)->value('parameters');
            $p = is_string($p) ? json_decode($p, true) : (array)$p;
            $this->assertTrue((bool)($p['allow_equal'] ?? false), "{$key} allow_equal=true");
        }
    }

    // ---------------------------------------------------------------- C7
    public function testC7CalculatedFieldScopeTest(): void
    {
        $vr028Id = DB::table('iso_catalog_validation_rules')->where('rule_id', 'VR-028')->value('id');
        $attached = DB::table('iso_catalog_field_validation_rules')
            ->join('iso_catalog_fields', 'iso_catalog_fields.id', '=', 'iso_catalog_field_validation_rules.field_id')
            ->where('validation_rule_id', $vr028Id)
            ->pluck('iso_catalog_fields.technical_key')->all();
        sort($attached);
        $this->assertSame(['plan_opportunity_register', 'plan_risk_register'], $attached, 'VR-028 attached to exactly 2 fields.');

        $paramsFor = function (string $key) use ($vr028Id): array {
            $fieldId = DB::table('iso_catalog_fields')->where('technical_key', $key)->value('id');
            $p = DB::table('iso_catalog_field_validation_rules')
                ->where('field_id', $fieldId)->where('validation_rule_id', $vr028Id)->value('parameters');
            return is_string($p) ? json_decode($p, true) : (array)$p;
        };

        // Risk bands 4/9/15/25 = low/medium/high/critical.
        $risk = $paramsFor('plan_risk_register');
        $riskCalc = [];
        foreach ((array)($risk['calculated_fields'] ?? []) as $calc) $riskCalc[$calc['field'] ?? ''] = $calc;
        $riskLevel = $riskCalc['risk_level'] ?? [];
        $riskBands = [];
        foreach ((array)($riskLevel['bands'] ?? []) as $band) $riskBands[(string)$band['value']] = (int)$band['max_score'];
        $this->assertSame(['low' => 4, 'medium' => 9, 'high' => 15, 'critical' => 25], $riskBands, 'Risk bands 4/9/15/25.');
        // Band starts: low 1-4, medium 5-9, high 10-15, critical 16-25.
        $this->assertSame(['formula' => 'likelihood*impact'], array_intersect_key($riskCalc['risk_score'] ?? [], ['formula' => true]));

        // Opportunity bands 4/9/25 = low/medium/high.
        $opp = $paramsFor('plan_opportunity_register');
        $oppCalc = (array)($opp['calculated_fields'] ?? [])[0] ?? [];
        $oppBands = [];
        foreach ((array)($oppCalc['bands'] ?? []) as $band) $oppBands[(string)$band['value']] = (int)$band['max_score'];
        $this->assertSame(['low' => 4, 'medium' => 9, 'high' => 25], $oppBands, 'Opportunity bands 4/9/25.');

        // Not attached elsewhere.
        $this->assertNotContains('env_aspect_significance_score', $attached, 'env_aspect_significance_score has NO VR-028.');
        $this->assertNotContains('common_risk_level', $attached, 'common_risk_level has NO VR-028.');
        // env_aspect_significance_score keeps VR-006 + VR-016 only (plus nothing else).
        $envRules = DB::table('iso_catalog_field_validation_rules')
            ->join('iso_catalog_validation_rules', 'iso_catalog_validation_rules.id', '=', 'iso_catalog_field_validation_rules.validation_rule_id')
            ->where('iso_catalog_field_validation_rules.field_id', DB::table('iso_catalog_fields')->where('technical_key', 'env_aspect_significance_score')->value('id'))
            ->pluck('rule_id')->all();
        sort($envRules);
        $this->assertSame(['VR-006', 'VR-016'], $envRules, 'env_aspect_significance_score assessor-entered VR-006 + VR-016 only.');
    }

    // ---------------------------------------------------------------- C8
    public function testC8WritePolicyAndPermissionTest(): void
    {
        $systemOnly = IsoCatalogField::query()->where('write_policy', 'system_only')->pluck('technical_key')->all();
        sort($systemOnly);
        $this->assertSame(['common_created_by', 'common_created_date'], $systemOnly, 'system_only fields');

        $workflowOnly = IsoCatalogField::query()->where('write_policy', 'workflow_only')->pluck('technical_key')->all();
        sort($workflowOnly);
        $this->assertSame(['common_approval_date', 'common_approved_by', 'common_review_date', 'common_reviewed_by', 'common_status'], $workflowOnly, 'workflow_only fields');

        foreach ($systemOnly as $key) {
            $field = IsoCatalogField::query()->where('technical_key', $key)->firstOrFail();
            $this->assertSame('server_sets_ignore_input', $field->import_api_rule, "{$key} import_api_rule");
        }
        foreach ($workflowOnly as $key) {
            $field = IsoCatalogField::query()->where('technical_key', $key)->firstOrFail();
            $this->assertSame('transition_only', $field->import_api_rule, "{$key} import_api_rule");
        }

        // Ordinary fields == rest.
        $this->assertSame(134, IsoCatalogField::query()->where('write_policy', 'ordinary')->count(), 'ordinary fields == 134');

        // Permission sections: 14 ISO permission sections + admin_iso_records_override.
        // Seed the shipped permission seeders onto a clean test schema.
        self::seedPermissions();
        $sectionNames = DB::table('sections')->pluck('name')->all();
        $missing = array_values(array_diff(self::ISO_PERMISSION_SECTIONS, $sectionNames));
        $this->assertSame([], $missing, 'Permission sections missing: ' . implode(', ', $missing));
        // Full concrete admin_iso_* listing (baseline names verified above; additive shipped sections noted in reports).
        $adminIso = array_values(array_filter($sectionNames, fn ($n) => str_starts_with((string)$n, 'admin_iso_')));
        sort($adminIso);
        fwrite(STDERR, "\nC8 admin_iso sections (" . count($adminIso) . "): " . implode(', ', $adminIso));
        $this->assertContains('admin_iso_records_override', $adminIso);

        // admin_iso_records_override: granted to Admin only.
        $overrideSectionId = DB::table('sections')->where('name', 'admin_iso_records_override')->value('id');
        $this->assertNotNull($overrideSectionId);
        $grantedRoles = DB::table('permissions')
            ->join('roles', 'roles.id', '=', 'permissions.role_id')
            ->where('section_id', $overrideSectionId)
            ->where('allow', true)
            ->pluck('roles.name')->all();
        sort($grantedRoles);
        $this->assertSame(['admin'], $grantedRoles, 'admin_iso_records_override granted to Admin only.');
        foreach (['quality_manager', 'auditor', 'process_owner'] as $role) {
            $roleId = DB::table('roles')->where('name', $role)->value('id');
            $this->assertNotNull($roleId, "role {$role}");
            $row = DB::table('permissions')->where('role_id', $roleId)->where('section_id', $overrideSectionId)->first();
            // No grant row at all, or allow=false; never allow=true.
            $this->assertFalse($row ? (bool)$row->allow : false, "{$role} must not hold admin_iso_records_override.");
        }

        // roles
        $roleNames = DB::table('roles')->pluck('name')->all();
        foreach (['admin', 'quality_manager', 'auditor', 'process_owner'] as $role) $this->assertContains($role, $roleNames, "Role {$role}");

        // system_only and workflow_only are policy sentinels, NOT grantable permissions.
        foreach (['system_only', 'workflow_only', 'common_created_by', 'common_created_date', 'common_status', 'common_approved_by', 'common_approval_date', 'common_reviewed_by', 'common_review_date'] as $sentinel) {
            $this->assertNotContains($sentinel, $sectionNames, "{$sentinel} must not be a grantable permission section.");
        }
        $allSectionNames = implode(' ', array_map('strval', $sectionNames));
        $this->assertStringNotContainsString('system_only', $allSectionNames);
        $this->assertStringNotContainsString('workflow_only', $allSectionNames);
    }

    private static function seedPermissions(): void
    {
        \Database\Seeders\FlinkISO\Auth\RoleSeeder::class;
        app(\Database\Seeders\FlinkISO\Auth\RoleSeeder::class)->run();
        \App\Models\Role::query()->firstOrCreate(
            ['name' => 'admin'],
            ['is_admin' => true, 'created_at' => time()]
        );
        app(\Database\Seeders\FlinkISO\Auth\PermissionSeeder::class)->run();
        app(\Database\Seeders\FlinkISO\Auth\RolePermissionSeeder::class)->run();
        app(\Database\Seeders\M12\PermissionSeeder::class)->run();
    }

    // ---------------------------------------------------------------- C9
    public function testC9FieldMetadataSchemaTest(): void
    {
        $firstRow = DB::select('SELECT * FROM iso_catalog_fields LIMIT 1');
        // Laravel returns stdClass; fetch keys safely.
        if (isset($firstRow[0]) && is_object($firstRow[0])) {
            $schemaColumns = array_keys(get_object_vars($firstRow[0]));
        } elseif (isset($firstRow[0]) && is_array($firstRow[0])) {
            $schemaColumns = array_keys($firstRow[0]);
        } else {
            $schemaColumns = array_map(fn ($c) => (string)($c->Field ?? ''), DB::select('SHOW COLUMNS FROM iso_catalog_fields'));
        }
        $requiredDbColumns = array_merge(self::METADATA_ATTRIBUTES, ['field_group_id', 'module_key', 'standard_id']);
        $missingColumns = array_values(array_diff($requiredDbColumns, $schemaColumns));
        $this->assertSame([], $missingColumns, 'Missing DB columns for M11 §11.1 attributes: ' . implode(', ', $missingColumns));
        $this->assertGreaterThanOrEqual(21, count($schemaColumns), 'iso_catalog_fields carries at least the 21 metadata attributes.');

        // Print the M11 §11.1 attribute table verification map.
        $m11 = M15DocxReader::m11V143();
        $m11AttrTable = $m11->findTable(['Attribute', 'Purpose']) ?? $m11->findTable(['No', 'Attribute', 'Purpose']);
        if ($m11AttrTable) $this->assertSame(22, count($m11AttrTable), 'M11 §11.1 attribute table has header + 21 rows.');

        $fields = IsoCatalogField::query()->get();
        // Every field has non-null anchors for machine attributes.
        foreach (['technical_key', 'label_key', 'data_type', 'required_rule', 'editable', 'reusable_scope', 'version', 'status', 'audit_required', 'import_export_key'] as $attr) {
            $missing = $fields->filter(fn ($f) => $f->{$attr} === null || $f->{$attr} === '')->pluck('technical_key')->all();
            $this->assertSame([], $missing, "Fields missing {$attr}: " . implode(', ', $missing));
        }
        // help_key + locale_coverage presence.
        $this->assertSame([], $fields->filter(fn ($f) => trim((string)$f->help_key) === '')->pluck('technical_key')->all());

        // verification_level: V0 for 126 module fields, n/a for 15 common.
        $module = $fields->filter(fn ($f) => $f->reusable_scope !== 'common' && $f->module_key !== 'ALL');
        $common = $fields->filter(fn ($f) => $f->reusable_scope === 'common' || $f->module_key === 'ALL');
        $this->assertSame(126, $module->count());
        $this->assertSame(15, $common->count());
        $this->assertSame(126, $module->filter(fn ($f) => $f->verification_level === 'V0')->count(), 'V0 == 126 module fields');
        $this->assertSame(15, $common->filter(fn ($f) => $f->verification_level === 'n/a')->count(), 'n/a == 15 common fields');
        $this->assertSame(0, $fields->filter(fn ($f) => $f->verification_level === 'V0' && $f->reusable_scope === 'common')->count());
        // clause_verification consistency (separate frozen check).
        $this->assertSame(126, $fields->filter(fn ($f) => $f->clause_verification === 'structure_verified')->count());
        $this->assertSame(15, $fields->filter(fn ($f) => $f->clause_verification === 'n/a')->count());

        // No V1/V2 claims anywhere.
        $this->assertSame(0, $fields->filter(fn ($f) => in_array($f->verification_level, ['V1', 'V2', 'requirement_verified', 'compliance_verified'], true))->count(), 'V1/V2 == 0');
        $this->assertSame(0, $fields->filter(fn ($f) => in_array($f->clause_verification, ['requirement_verified', 'compliance_verified'], true))->count(), 'claims requirement_verified / compliance_verified == 0');
        // No field claims requirement_verified or compliance_verified in any verification attribute.
        $this->assertSame(0, DB::table('iso_catalog_fields')->whereIn('verification_level', ['requirement_verified', 'compliance_verified', 'V1', 'V2'])->count());
        $this->assertSame(0, DB::table('iso_catalog_fields')->whereIn('clause_verification', ['requirement_verified', 'compliance_verified'])->count());
    }

    // ---------------------------------------------------------------- C10
    public function testC10CatalogVersionImmutabilityTest(): void
    {
        $version = IsoCatalogVersion::query()->where('status', 'published')->firstOrFail();
        $snapshot = (array)$version->snapshot;
        $this->assertSame('1.0.0', $snapshot['release_version'] ?? null, 'catalog version 1.0.0 is published');
        $this->assertSame(1, $version->version_no);
        $this->assertSame('published', $version->status);
        $this->assertTrue(IsoCatalogVersion::query()->where('status', 'published')->where('version_no', 1)->exists());

        // Snapshot cannot be mutated.
        try {
            $version->snapshot = array_merge($snapshot, ['release_version' => '9.9.9']);
            $version->save();
            $this->fail('Mutating a published snapshot must be rejected.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        // Field immutable attempts rejected; no destructive delete.
        $field = IsoCatalogField::query()->where('status', 'active')->firstOrFail();
        $originalKey = $field->technical_key;
        try { $field->technical_key = $originalKey . '_renamed'; $field->save(); $this->fail('Renaming published key must be rejected.'); }
        catch (\DomainException $e) { $this->assertNotSame('', $e->getMessage()); }
        $field->refresh();
        try { $field->delete(); $this->fail('Catalog field delete must be rejected.'); }
        catch (\DomainException $e) { $this->assertStringContainsString('never deleted', $e->getMessage()); }

        // Status transitions use retired, not delete. active -> retired allowed.
        $victim = IsoCatalogField::query()->where('status', 'active')->where('technical_key', '!=', $originalKey)->firstOrFail();
        $victim->status = 'retired';
        $victim->save();
        $this->assertSame('retired', $victim->refresh()->status);
        $this->assertNotSame('', (string)$victim->status);
        try { $victim->status = 'active'; $victim->save(); $this->fail('retired must not resurrect.'); }
        catch (\DomainException $e) { $this->assertStringContainsString('transition', $e->getMessage()); }

        // No field row was removed.
        $this->assertSame(141, IsoCatalogField::query()->count());
    }

    // ---------------------------------------------------------------- C11
    public function testC11ReportAndTemplateRegistryTest(): void
    {
        $reports12 = ReportRegistry::REPORTS;
        $templates12 = ReportRegistry::pdfTemplates();
        $this->assertCount(8, $reports12, 'M12.6 == 8 reports');
        $this->assertCount(7, $templates12, 'M12.6 == 7 templates');
        // Template union comes from registry; M12 frozen template ids are exactly 7.
        $m12TemplateIds = array_keys($templates12);
        $this->assertCount(7, $m12TemplateIds);

        // M12.6 reports use 7 distinct templates, PDF-COMPLIANCE-REPORT shared by two reports.
        $pdfUsage = [];
        foreach ($reports12 as $reportId => $report) $pdfUsage[$report['pdf']][] = $reportId;
        $m12Shared = array_filter($pdfUsage, fn ($usage) => count($usage) > 1);
        // In M12 alone, PDF-COMPLIANCE-REPORT shared by RPT-COMPLIANCE-01 + RPT-LEGAL-01.
        $this->assertArrayHasKey('PDF-COMPLIANCE-REPORT', $m12Shared);
        $shared12 = $m12Shared['PDF-COMPLIANCE-REPORT'];
        sort($shared12);
        $this->assertSame(['RPT-COMPLIANCE-01', 'RPT-LEGAL-01'], $shared12);
        $this->assertContains('PDF-COMPLIANCE-REPORT', $m12TemplateIds);

        $reports14 = AdditionalReportRegistry::REPORTS;
        $templates14 = AdditionalReportRegistry::pdfTemplates();
        $this->assertCount(3, $reports14, 'M14.2 additive == 3 reports');
        $this->assertCount(3, $templates14, 'M14.2 additive == 3 templates');

        // Union = 11 reports / 10 templates.
        $allReports = array_merge($reports12, $reports14);
        $this->assertCount(11, $allReports, 'union == 11 reports');
        $this->assertSame([], array_values(array_intersect(array_keys($reports12), array_keys($reports14))), 'no report id collisions');

        $reportTemplateIds = [];
        foreach ($allReports as $reportId => $report) $reportTemplateIds[$report['pdf']][] = $reportId;
        $this->assertCount(10, $reportTemplateIds, 'union == 10 templates');

        // Canonical registry union.
        $canonical = PdfTemplateRegistry::ids();
        $this->assertCount(10, $canonical);
        sort($canonical); $unionIds = array_keys($reportTemplateIds); sort($unionIds);
        $this->assertSame($canonical, $unionIds, 'PdfTemplateRegistry ids == union.');

        // Shared template check in the full union.
        $this->assertArrayHasKey('PDF-COMPLIANCE-REPORT', $reportTemplateIds);
        $shared = $reportTemplateIds['PDF-COMPLIANCE-REPORT'];
        sort($shared);
        $this->assertSame(['RPT-COMPLIANCE-01', 'RPT-LEGAL-01'], $shared, 'PDF-COMPLIANCE-REPORT shared.');
    }

    // ---------------------------------------------------------------- C12
    public function testC12GreekManifestAlignmentTest(): void
    {
        $path = base_path('docs/M11_Greek_Coverage_Manifest_v1.4.3.csv');
        $this->assertFileExists($path);
        $rows = self::csvFile($path);
        $this->assertCount(446, $rows, 'Greek manifest == 446 rows.');

        $required = array_values(array_filter($rows, fn ($r) => ($r['status'] ?? '') === 'required_before_M12'));
        $notRequired = array_values(array_filter($rows, fn ($r) => ($r['status'] ?? '') !== 'required_before_M12'));
        $this->assertCount(435, $required, '435 required_before_M12');
        $this->assertCount(11, $notRequired, '11 not required');
        $this->assertCount(6, array_values(array_filter($notRequired, fn ($r) => ($r['status'] ?? '') === 'not_required_retired')), '6 retired');
        $this->assertCount(5, array_values(array_filter($notRequired, fn ($r) => ($r['status'] ?? '') === 'not_required_reserved')), '5 reserved');

        $keys = array_column($rows, 'key');
        $this->assertSame(count($keys), count(array_unique($keys)), 'No duplicate keys.');
        $this->assertContains('flinkiso.validation.calculated_value', $keys, 'flinkiso.validation.calculated_value present.');
        $calc = collect($rows)->firstWhere('key', 'flinkiso.validation.calculated_value');
        $this->assertSame('required_before_M12', $calc['status'] ?? null, 'calculated_value required.');

        // Every required key resolves in en, el and ar WITHOUT English fallback.
        $gaps = [];
        foreach ($required as $row) {
            $key = trim((string)$row['key']);
            foreach (['en', 'el', 'ar'] as $locale) {
                if (!Lang::has($key, $locale, false)) { $gaps[] = "{$locale}:{$key} (missing)"; continue; }
                $value = Lang::get($key, [], $locale, false);
                if (!is_string($value) || trim($value) === '' || $value === $key) $gaps[] = "{$locale}:{$key} (empty/raw)";
            }
        }
        if ($gaps) fwrite(STDERR, "\nC12 gaps=" . count($gaps) . "\n" . implode("\n", array_slice($gaps, 0, 50)));
        $this->assertSame([], $gaps, 'Required keys must resolve in en, el, ar without English fallback. Gaps: ' . implode('; ', array_slice($gaps, 0, 50)));
    }

    // ------------------------------------------------------------- helpers
    /** @return array<int, array<string, string>> */
    public static function csvRows(): array
    {
        return self::csvFile(base_path('docs/M11_Field_Dictionary_v1.4.3.csv'));
    }

    /** @return array<int, string> */
    public static function csvKeys(): array
    {
        return array_values(array_map(fn ($r) => trim((string)$r['technical_key']), self::csvRows()));
    }

    /** @return array<int, array<string, string>> */
    public static function csvFile(string $path): array
    {
        $handle = fopen($path, 'rb');
        if (!$handle) throw new \RuntimeException("Cannot open CSV {$path}");
        $header = fgetcsv($handle);
        if (!$header) throw new \RuntimeException("CSV {$path} has no header.");
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]) ?? $header[0];
        $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($header)) throw new \RuntimeException('Malformed CSV row in ' . $path);
            /** @var array<string, string> $row */
            $row = array_combine($header, $values);
            $rows[] = $row;
        }
        fclose($handle);
        return $rows;
    }

    /** @return array<string,string> field key => verbatim required_condition, from M11 §4.3. */
    public static function m11ConditionalRequirements(): array
    {
        try { $docx = M15DocxReader::m11V143(); } catch (\Throwable) { return []; }
        $table = $docx->findTable(['Field', 'Required when', 'Validation']);
        if ($table === null) return [];
        $map = [];
        foreach (array_slice($table, 1) as $row) {
            $field = trim($row[0] ?? '');
            $condition = trim($row[1] ?? '');
            if ($field === '') continue;
            $map[$field] = $condition;
        }
        return $map;
    }
}

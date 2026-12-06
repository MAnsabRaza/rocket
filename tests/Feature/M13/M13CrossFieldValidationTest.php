<?php

namespace Tests\Feature\M13;

use App\Exceptions\CircularDependencyException;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogValidationRule;
use App\Services\IsoCatalog\CrossFieldValidationEngine;
use App\Services\IsoCatalog\DependencyGraph;
use App\Services\IsoCatalog\SafeConditionParser;
use App\Services\IsoCatalog\ValidationEngine;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\FlinkISOTestCase;

/** M13.3 Cross-Field Validation Enhancement. CF1-CF8. Additive; no new fields/rules; no UI. */
class M13CrossFieldValidationTest extends FlinkISOTestCase
{
    private CrossFieldValidationEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = app(CrossFieldValidationEngine::class);
    }

    /** CF1: nested conditions AND OR NOT parentheses + nulls. */
    public function testCF1NestedConditionTest(): void
    {
        $e = $this->engine;
        $data = ['common_status'=>'approved','common_department'=>'QA','common_process'=>null,'common_risk_level'=>'high','mon_calibration_result'=>'pass'];

        $this->assertTrue($e->evaluateExpression('status_in(approved,published) AND common_department IS NOT NULL', $data, 'planning'));
        $this->assertTrue($e->evaluateExpression('module_in(planning,corrective_action) OR common_risk_level = high', $data, 'planning'));
        $this->assertTrue($e->evaluateExpression('module_in(planning,corrective_action) OR common_risk_level = high', $data, 'other'));
        $this->assertTrue($e->evaluateExpression('NOT status_in(draft,returned)', $data, 'planning'));
        $this->assertTrue($e->evaluateExpression('(status_in(approved,published) AND common_department IS NOT NULL) OR module_in(planning)', $data, 'planning'));
        $this->assertTrue($e->evaluateExpression('(status_in(draft) AND common_department IS NOT NULL) OR module_in(planning)', $data, 'planning'));
        $this->assertFalse($e->evaluateExpression('(status_in(approved,published) AND common_department IS NOT NULL) OR module_in(planning)', $data, 'other'));
        $this->assertTrue($e->evaluateExpression('common_process IS NULL', $data, 'planning'));
        $this->assertFalse($e->evaluateExpression('common_department IS NULL', $data, 'planning'));
        $this->assertTrue($e->evaluateExpression('NOT common_process IS NOT NULL', $data, 'planning'));
        $this->assertTrue($e->evaluateExpression('set_together(mon_calibration_result)', $data + ['mon_calibration_date'=>'2026-01-01'], 'monitoring_resources'));

        // cache compiled AST
        $p = new SafeConditionParser();
        $ast1 = $p->parse('status_in(approved) AND (common_department IS NOT NULL OR NOT module_in(planning))');
        $ast2 = $p->parse('status_in(approved) AND (common_department IS NOT NULL OR NOT module_in(planning))');
        $this->assertSame($ast1, $ast2);
    }

    /** CF2: numeric comparisons >= <= > < = != plus nulls/type mismatch. */
    public function testCF2NumericComparisonTest(): void
    {
        $e = $this->engine;
        $data = ['perf_target_value'=>10,'perf_metric_value'=>5,'plan_objective_target'=>0,'env_aspect_significance_score'=>5,'x'=>null,'s'=>'a'];

        $this->assertTrue($e->evaluateExpression('perf_target_value >= perf_metric_value', $data));
        $this->assertFalse($e->evaluateExpression('perf_target_value <= perf_metric_value', $data));
        $this->assertTrue($e->evaluateExpression('perf_target_value > perf_metric_value', $data));
        $this->assertFalse($e->evaluateExpression('perf_target_value < perf_metric_value', $data));
        $this->assertTrue($e->evaluateExpression('perf_target_value != perf_metric_value', $data));
        $this->assertTrue($e->evaluateExpression('perf_target_value = 10', $data));
        $this->assertFalse($e->evaluateExpression('perf_target_value = perf_metric_value', $data));
        $this->assertTrue($e->evaluateExpression('env_aspect_significance_score >= 1 AND env_aspect_significance_score <= 25', $data));
        $this->assertTrue($e->evaluateExpression('plan_objective_target >= 0', $data));

        // null + type mismatch edges
        $this->assertFalse($e->evaluateExpression('x >= 1', $data));
        $this->assertFalse($e->evaluateExpression('x = 1', $data));
        $this->assertFalse($e->evaluateExpression('s >= 1', $data));
        $this->assertFalse($e->evaluateExpression('s = 1', $data));

        // `applyNumericComparisons` rejects `plan_objective_target < 0`.
        $field = $this->field('plan_objective_target');
        $this->expectException(ValidationException::class);
        $e->applyNumericComparisons(['plan_objective_target'=>-1], [$field], 'planning');
    }

    /** CF3: mutual_exclusivity XOR + SET_TOGETHER + edges. */
    public function testCF3MutualExclusivityTest(): void
    {
        $e = $this->engine;
        $xorRule = new IsoCatalogValidationRule(['rule_id'=>'MUTUAL_EXCLUSIVITY','rule_type'=>'mutual_exclusivity','status'=>'active']);
        $xorRule->setRelation('pivot', new Pivot(['parameters'=>['fields'=>['common_department','common_process'],'mode'=>'xor']]));
        $xorField = $this->field('common_department');
        $xorField->setRelation('validationRules', collect([$xorRule]));
        $fields = [$xorField, $this->field('common_process')];

        // exactly one
        $e->applyMutualExclusivity(['common_department'=>'QA','common_process'=>null], $fields);
        $e->applyMutualExclusivity(['common_department'=>null,'common_process'=>'P1'], $fields);
        // all empty -> reject for explicit xor rule
        try { $e->applyMutualExclusivity(['common_department'=>null,'common_process'=>null], $fields); $this->fail('xor all empty must fail'); } catch (ValidationException $e2) { $this->assertTrue(true); }
        // both -> reject for explicit xor rule
        try { $e->applyMutualExclusivity(['common_department'=>'QA','common_process'=>'P1'], $fields); $this->fail('xor both must fail'); } catch (ValidationException $e2) { $this->assertTrue(true); }

        // SET_TOGETHER mon_calibration_date + mon_calibration_result
        $calFields = [$this->field('mon_calibration_date'), $this->field('mon_calibration_result')];
        $e->applyMutualExclusivity(['mon_calibration_date'=>null,'mon_calibration_result'=>null], $calFields);
        $e->applyMutualExclusivity(['mon_calibration_date'=>'2026-01-01','mon_calibration_result'=>'pass'], $calFields);
        try { $e->applyMutualExclusivity(['mon_calibration_date'=>'2026-01-01','mon_calibration_result'=>null], $calFields); $this->fail('set_together partial must fail'); } catch (ValidationException $e2) { $this->assertTrue(true); }

        // set_together rule type
        $stRule = new IsoCatalogValidationRule(['rule_id'=>'MUTUAL_EXCLUSIVITY','rule_type'=>'mutual_exclusivity','status'=>'active']);
        $stRule->setRelation('pivot', new Pivot(['parameters'=>['fields'=>['a','b'],'mode'=>'set_together']]));
        $stField = $this->field('a'); $stField->setRelation('validationRules', collect([$stRule]));
        $e->applyMutualExclusivity(['a'=>null,'b'=>null], [$stField, $this->field('b')]);
        $e->applyMutualExclusivity(['a'=>1,'b'=>1], [$stField, $this->field('b')]);
        try { $e->applyMutualExclusivity(['a'=>1,'b'=>null], [$stField, $this->field('b')]); $this->fail('set_together partial must fail'); } catch (ValidationException $e2) { $this->assertTrue(true); }

        // no new `VR-029` rule id
        $this->assertSame('mutual_exclusivity', CrossFieldValidationEngine::MUTUAL_EXCLUSIVITY);
    }

    /** CF4: dependency chains auto-updates hide/show + topological order. */
    public function testCF4DependencyChainTest(): void
    {
        $e = $this->engine;
        $fields = [$this->field('common_status'), $this->field('common_approval_date'), $this->field('mon_calibration_result'), $this->field('mon_next_calibration_date')];

        $out = $e->applyDependencyChains(['common_status'=>'approved'], $fields, 'planning');
        $this->assertArrayHasKey('common_approval_date', $out);
        $this->assertNotNull($out['common_approval_date']);

        $result = app(\App\Services\IsoCatalog\DependencyEngine::class)->apply($fields, ['mon_calibration_result'=>'fail'], 'monitoring_resources');
        $this->assertFalse($result['visibility']['mon_next_calibration_date']);

        $result = app(\App\Services\IsoCatalog\DependencyEngine::class)->apply($fields, ['mon_calibration_result'=>'pass'], 'monitoring_resources');
        $this->assertTrue($result['visibility']['mon_next_calibration_date']);
    }

    /** CF5: circular dependencies throw. */
    public function testCF5CircularDependencyTest(): void
    {
        $g = new DependencyGraph();
        $g->addEdge('a','b'); $g->addEdge('b','c');
        $this->assertSame(['c','b','a'], $g->topologicalSort());

        $cycle = new DependencyGraph();
        $cycle->addEdge('a','b'); $cycle->addEdge('b','a');
        $this->expectException(CircularDependencyException::class);
        $cycle->topologicalSort();
    }

    /** CF6: performance 100/1000/5000 < 5s. */
    public function testCF6PerformanceTest(): void
    {
        $e = $this->engine;
        $expression = 'common_status = approved AND (common_department IS NOT NULL OR NOT module_in(planning))';
        foreach ([100, 1000, 5000] as $count) {
            $records = [];
            for ($i=0; $i<$count; $i++) $records[] = ['common_status'=>'approved','common_department'=>'QA','common_process'=>null];
            $start = microtime(true);
            $out = $e->evaluateBatch($expression, $records, 'planning');
            $elapsed = microtime(true) - $start;
            $this->assertCount($count, $out);
            $this->assertLessThan(5.0, $elapsed, "evaluateBatch $count too slow: $elapsed");
        }

        // batch validation path uses DB transaction.
        $fields = [$this->field('name','always')];
        $start = microtime(true);
        $out = $e->validateBatch([['name'=>'a'],['name'=>'b'],['name'=>'c']], $fields, 'planning');
        $this->assertCount(3, $out);
        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    /** CF7: backward compatibility with M12 simple grammar + existing rules. */
    public function testCF7BackwardCompatibilityTest(): void
    {
        $e = $this->engine;
        $data = ['common_status'=>'approved','common_department'=>'QA','mon_calibration_date'=>'2026-01-01','mon_calibration_result'=>'pass','a'=>1,'b'=>2];
        $this->assertTrue($e->evaluateExpression('status_in(approved,published)', $data, 'planning'));
        $this->assertTrue($e->evaluateExpression('module_in(planning,corrective_action)', $data, 'planning'));
        $this->assertTrue($e->evaluateExpression('required_unless_set(common_process)', $data + ['common_process'=>null], 'planning'));
        $this->assertTrue($e->evaluateExpression('set_together(mon_calibration_result)', $data, 'monitoring_resources'));
        $this->assertTrue($e->evaluateExpression('common_status_in(approved,published)', $data, 'planning'));
        // plain ValidationEngine still works (no modification)
        $this->assertTrue(app(ValidationEngine::class)->evaluateExpression('status_in(approved,published)', $data, 'planning'));
        // `set_together` validation still works through parent
        $f1=$this->field('mon_calibration_date','conditional','set_together(mon_calibration_result)');
        $f2=$this->field('mon_calibration_result','conditional','set_together(mon_calibration_date)');
        $e->validate(['mon_calibration_date'=>'2026-01-01','mon_calibration_result'=>'pass'], [$f1,$f2], 'monitoring_resources');
        $this->assertTrue(true);
    }

    /** CF8: edge cases null, type mismatch, empty expressions. */
    public function testCF8EdgeCaseTest(): void
    {
        $e = $this->engine;
        $data = ['a'=>null,'b'=>'','c'=>'x','n'=>'not-a-number','z'=>0,'t'=>true,'f'=>false];

        $this->assertTrue($e->evaluateExpression('a IS NULL', $data));
        $this->assertFalse($e->evaluateExpression('a IS NOT NULL', $data));
        $this->assertTrue($e->evaluateExpression('b = ""', $data));
        $this->assertFalse($e->evaluateExpression('a >= 1', $data));
        $this->assertFalse($e->evaluateExpression('n >= 1', $data));
        $this->assertFalse($e->evaluateExpression('n = 1', $data));
        $this->assertFalse($e->evaluateExpression('c = 1', $data));
        $this->assertTrue($e->evaluateExpression('z = 0', $data));
        $this->assertTrue($e->evaluateExpression('t = true', $data));
        $this->assertTrue($e->evaluateExpression('NOT f', $data));

        try { $e->evaluateExpression('', $data); $this->fail('empty expression'); } catch (\InvalidArgumentException $e2) { $this->assertTrue(true); }
        try { $e->evaluateExpression('   ', $data); $this->fail('blank expression'); } catch (\InvalidArgumentException $e2) { $this->assertTrue(true); }
        try { $e->evaluateExpression('unknown_fn(a)', $data); $this->fail('unknown fn'); } catch (\InvalidArgumentException $e2) { $this->assertTrue(true); }
        // no eval
        try { $e->evaluateExpression('eval(a)', $data); $this->fail('eval'); } catch (\InvalidArgumentException $e2) { $this->assertTrue(true); }
        try { $e->evaluateExpression('system("ls")', $data); $this->fail('system'); } catch (\InvalidArgumentException $e2) { $this->assertTrue(true); }
    }

    private function field(string $key, string $required='optional', ?string $condition=null): IsoCatalogField
    {
        $f = new IsoCatalogField(['technical_key'=>$key,'data_type'=>'string:100','required_rule'=>$required,'required_condition'=>$condition,'validation_parameters'=>[]]);
        $f->setRelation('validationRules', collect());
        $f->setRelation('dependencies', collect());
        return $f;
    }
}

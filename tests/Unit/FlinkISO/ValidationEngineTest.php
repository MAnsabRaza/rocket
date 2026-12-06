<?php
namespace Tests\Unit\FlinkISO;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogValidationRule;
use App\Services\IsoCatalog\ValidationEngine;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\Support\CatalogSqlite;
use Tests\FlinkISOTestCase;

class ValidationEngineTest extends FlinkISOTestCase
{
    use CatalogSqlite;
    protected ValidationEngine $engine;
    protected function setUp(): void { parent::setUp(); $this->useIsoCatalogSqlite(); $this->engine=new ValidationEngine(); }

    public function testEvaluateCondition_statusIn_returnsTrueWhenMatch(): void { $this->assertTrue($this->engine->evaluateExpression('status_in(submitted,returned)',['common_status'=>'submitted'])); }
    public function testEvaluateCondition_statusIn_returnsFalseWhenNoMatch(): void { $this->assertFalse($this->engine->evaluateExpression('status_in(submitted,returned)',['common_status'=>'draft'])); }
    public function testEvaluateCondition_moduleIn_returnsTrueWhenMatch(): void { $this->assertTrue($this->engine->evaluateExpression('module_in(internal_audit,qms)',['common_status'=>'draft'],'qms')); }
    public function testEvaluateCondition_requiredUnlessSet_returnsTrueWhenFieldEmpty(): void { $this->assertTrue($this->engine->evaluateExpression('required_unless_set(common_process)',['common_process'=>''])); }
    public function testEvaluateCondition_setTogether_returnsTrueWhenCounterpartSet(): void { $this->assertTrue($this->engine->evaluateExpression('set_together(mon_calibration_result)',['mon_calibration_result'=>'pass'])); }
    public function testSetTogether_allowsBothSetOrNeitherAndRejectsPartialPair(): void
    {
        $a=$this->field('mon_calibration_date','conditional','set_together(mon_calibration_result)');
        $b=$this->field('mon_calibration_result','conditional','set_together(mon_calibration_date)');
        $this->assertSame([], $this->engine->validate([],[$a,$b],'monitoring_resources'));
        $this->assertSame(['mon_calibration_date'=>'2026-01-01','mon_calibration_result'=>'pass'],$this->engine->validate(['mon_calibration_date'=>'2026-01-01','mon_calibration_result'=>'pass'],[$a,$b],'monitoring_resources'));
        try { $this->engine->validate(['mon_calibration_date'=>'2026-01-01'],[$a,$b],'monitoring_resources'); $this->fail('One-sided set_together pair must be rejected.'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('mon_calibration_result',$e->errors()); }
    }
    public function testEvaluateCondition_rejectsUnknownFunction(): void { $this->expectException(InvalidArgumentException::class); $this->engine->evaluateExpression('execute_php(system)',['common_status'=>'draft']); }
    public function testEvaluateCondition_rejectsMalformedExpression(): void { $this->expectException(InvalidArgumentException::class); $this->engine->evaluateExpression('status_in(submitted; eval(1))',['common_status'=>'draft']); }
    public function testBuildValidationRules_requiredField(): void { $f=$this->field('name','always'); $this->assertValidationFails([],[$f]); $this->assertSame(['name'=>'x'],$this->engine->validate(['name'=>'x'],[$f])); }
    public function testBuildValidationRules_conditionalRequired(): void { $f=$this->field('due','conditional','status_in(submitted)'); $this->assertValidationFails(['common_status'=>'submitted'],[$f]); $this->assertSame([],$this->engine->validate(['common_status'=>'draft'],[$f])); }
    public function testBuildValidationRules_numericRange(): void { $f=$this->field('score','optional',null,'VR-003',['min'=>1,'max'=>10]); $this->assertValidationFails(['score'=>11],[$f]); $this->assertSame(['score'=>8],$this->engine->validate(['score'=>8],[$f])); }
    public function testBuildValidationRules_dateOrder(): void { $f=$this->field('end_date','optional',null,'VR-021',['reference_field'=>'start_date','allow_equal'=>true]); $this->assertValidationFails(['start_date'=>'2026-01-10','end_date'=>'2026-01-09'],[$f]); $this->assertSame(['end_date'=>'2026-01-10'],$this->engine->validate(['start_date'=>'2026-01-10','end_date'=>'2026-01-10'],[$f])); }
    public function testBuildValidationRules_enumValue(): void
    {
        \Illuminate\Support\Facades\DB::table('iso_catalog_lookups')->insert(['technical_key'=>'LKP_TEST','label_key'=>'{}','version'=>1,'is_active'=>1,'created_at'=>now(),'updated_at'=>now()]);
        $id=\Illuminate\Support\Facades\DB::table('iso_catalog_lookups')->where('technical_key','LKP_TEST')->value('id');
        \Illuminate\Support\Facades\DB::table('iso_catalog_lookup_values')->insert(['lookup_id'=>$id,'value_key'=>'open','label_key'=>'{}','sort_order'=>1,'is_active'=>1,'created_at'=>now(),'updated_at'=>now()]);
        $f=$this->field('status','optional',null,'VR-005',['lookup_set'=>'LKP_TEST']);
        $this->assertSame(['status'=>'open'],$this->engine->validate(['status'=>'open'],[$f])); $this->assertValidationFails(['status'=>'invalid'],[$f]);
    }
    public function testBuildValidationRules_differentUser(): void { $f=$this->field('common_approved_by','optional',null,'VR-027',['reference_field'=>'common_created_by']); $this->assertValidationFails(['common_created_by'=>9,'common_approved_by'=>9],[$f]); $this->assertSame(['common_approved_by'=>11],$this->engine->validate(['common_created_by'=>9,'common_approved_by'=>11],[$f])); }

    private function field(string $key,string $required='optional',?string $condition=null,?string $ruleId=null,array $parameters=[]): IsoCatalogField
    {
        $field=new IsoCatalogField(['technical_key'=>$key,'data_type'=>'string:100','required_rule'=>$required,'required_condition'=>$condition,'validation_parameters'=>$ruleId?[$ruleId=>$parameters]:[]]);
        $rules=[];
        if($ruleId){$rule=new IsoCatalogValidationRule(['rule_id'=>$ruleId,'status'=>'active']);$rule->setRelation('pivot',new Pivot(['parameters'=>$parameters]));$rules[]=$rule;}
        $field->setRelation('validationRules',collect($rules));$field->setRelation('dependencies',collect());
        return $field;
    }
    private function assertValidationFails(array $data,array $fields): void { try { $this->engine->validate($data,$fields); $this->fail('Validation should have failed.'); } catch(ValidationException $e) { $this->assertNotEmpty($e->errors()); } }
}

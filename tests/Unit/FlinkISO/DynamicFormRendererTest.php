<?php
namespace Tests\Unit\FlinkISO;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use App\Models\IsoCatalogModule;
use App\Services\IsoCatalog\DynamicFormRenderer;
use Tests\Support\CatalogSqlite;
use Tests\FlinkISOTestCase;

class DynamicFormRendererTest extends FlinkISOTestCase
{
    use CatalogSqlite;
    protected function setUp(): void { parent::setUp(); $this->useIsoCatalogSqlite(); }

    public function testRenderForModule_returnsCorrectStructure(): void
    {
        $module=$this->module(); $this->field($module,'name','flinkiso.fields.name');
        $schema=app(DynamicFormRenderer::class)->forModule($module->id,'en');
        $this->assertSame(['context','locale','direction','fields'],array_keys($schema));
        $this->assertSame('ltr',$schema['direction']); $this->assertSame('name',$schema['fields'][0]['technical_key']);
    }
    public function testRenderForModule_resolvesLabels(): void
    {
        $module=$this->module(); $this->field($module,'content_label','iso_content.library','Fallback label');
        $schema=app(DynamicFormRenderer::class)->forModule($module->id,'en');
        $this->assertSame('ISO Content Library',$schema['fields'][0]['label']);
    }
    public function testRenderForModule_resolvesGreekLabels(): void
    {
        $module=$this->module(); $this->field($module,'content_label','iso_content.library','Fallback label');
        $schema=app(DynamicFormRenderer::class)->forModule($module->id,'el');
        $this->assertSame('Βιβλιοθήκη Περιεχομένου ISO',$schema['fields'][0]['label']); $this->assertSame('ltr',$schema['direction']);
    }
    public function testRenderForModule_resolvesLookupOptions(): void
    {
        $module=$this->module(); $lookup=IsoCatalogLookup::create(['technical_key'=>'LKP_TEST_STATE','label_key'=>['en'=>'State'],'version'=>1,'is_active'=>true]);
        IsoCatalogLookupValue::create(['lookup_id'=>$lookup->id,'value_key'=>'open','label_key'=>['en'=>'iso_content.library','el'=>'iso_content.library'],'sort_order'=>1,'is_active'=>true]);
        $this->field($module,'state','iso_content.status','Status','enum','LKP_TEST_STATE');
        $schema=app(DynamicFormRenderer::class)->forModule($module->id,'en');
        $this->assertSame([['value'=>'open','label'=>'ISO Content Library']],$schema['fields'][0]['lookup']['values']);
    }
    public function testRenderForModule_appliesRtlForArabic(): void
    {
        $module=$this->module(); $this->field($module,'name','iso_content.library');
        $this->assertSame('rtl',app(DynamicFormRenderer::class)->forModule($module->id,'ar')['direction']);
    }
    public function testRenderForModule_appliesLtrForGreek(): void
    {
        $module=$this->module(); $this->field($module,'name','iso_content.library');
        $this->assertSame('ltr',app(DynamicFormRenderer::class)->forModule($module->id,'el')['direction']);
    }

    private function module(): IsoCatalogModule { return IsoCatalogModule::create(['technical_key'=>'qms_test','name'=>['en'=>'QMS'],'description'=>['en'=>'Test'],'is_active'=>true]); }
    private function field(IsoCatalogModule $module,string $key,string $label,?string $fallback=null,string $type='string:100',?string $lookup=null): IsoCatalogField
    {
        return IsoCatalogField::create(['technical_key'=>$key,'label_key'=>$label,'label_en'=>$fallback ?: $key,'data_type'=>$type,'required_rule'=>'optional','validation_parameters'=>[],'locale_coverage'=>['en','el','ar'],'reusable_scope'=>'module','status'=>'active','module_key'=>$module->technical_key,'lookup_key'=>$lookup,'display_order'=>1]);
    }
}

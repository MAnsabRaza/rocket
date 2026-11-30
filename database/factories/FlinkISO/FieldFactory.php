<?php
namespace Database\Factories\FlinkISO;

use App\Models\IsoCatalogField;
use Illuminate\Database\Eloquent\Factories\Factory;

class FieldFactory extends Factory
{
    protected $model = IsoCatalogField::class;
    public function definition(): array { $key='test_field_'.$this->faker->unique()->lexify('????'); return ['technical_key'=>$key,'label_key'=>'flinkiso.fields.'.$key,'label_en'=>ucwords(str_replace('_',' ',$key)),'data_type'=>'string:100','required_rule'=>'optional','validation_parameters'=>[],'locale_coverage'=>['en','el','ar'],'reusable_scope'=>'module','status'=>'active','module_key'=>'test_module','display_order'=>1]; }
}

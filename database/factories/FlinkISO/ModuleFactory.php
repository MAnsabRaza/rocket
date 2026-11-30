<?php
namespace Database\Factories\FlinkISO;

use App\Models\IsoCatalogModule;
use Illuminate\Database\Eloquent\Factories\Factory;

class ModuleFactory extends Factory
{
    protected $model = IsoCatalogModule::class;
    public function definition(): array { $key='test_module_'.$this->faker->unique()->lexify('????'); return ['technical_key'=>$key,'name'=>['en'=>ucwords(str_replace('_',' ',$key)),'el'=>$key],'description'=>['en'=>'Test module'],'is_active'=>true]; }
}

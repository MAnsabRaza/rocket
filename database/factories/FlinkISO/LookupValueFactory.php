<?php
namespace Database\Factories\FlinkISO;

use App\Models\IsoCatalogLookupValue;
use Illuminate\Database\Eloquent\Factories\Factory;

class LookupValueFactory extends Factory
{
    protected $model = IsoCatalogLookupValue::class;
    public function definition(): array { $value=$this->faker->unique()->slug(2); return ['lookup_id'=>LookupFactory::new(),'value_key'=>$value,'label_key'=>['en'=>$value,'el'=>$value],'sort_order'=>1,'is_active'=>true]; }
}

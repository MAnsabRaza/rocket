<?php
namespace Database\Factories\FlinkISO;

use App\Models\IsoCatalogLookup;
use Illuminate\Database\Eloquent\Factories\Factory;

class LookupFactory extends Factory
{
    protected $model = IsoCatalogLookup::class;
    public function definition(): array { $key='LKP_TEST_'.$this->faker->unique()->numerify('###'); return ['technical_key'=>$key,'label_key'=>['en'=>$key,'el'=>$key],'version'=>1,'is_active'=>true]; }
}

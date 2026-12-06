<?php
namespace Database\Factories\FlinkISO;

use App\Models\IsoCatalogStandard;
use Illuminate\Database\Eloquent\Factories\Factory;

class StandardFactory extends Factory
{
    protected $model = IsoCatalogStandard::class;
    public function definition(): array { return ['code'=>'ISO '.strtoupper($this->faker->unique()->bothify('?? ####')),'title'=>$this->faker->sentence(4),'is_active'=>true]; }
}

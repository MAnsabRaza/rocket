<?php
namespace Database\Factories\FlinkISO;

use App\Models\IsoCatalogClause;
use Illuminate\Database\Eloquent\Factories\Factory;

class ClauseFactory extends Factory
{
    protected $model = IsoCatalogClause::class;
    public function definition(): array { return ['edition_id'=>EditionFactory::new(),'clause_number'=>$this->faker->unique()->numerify('#.#.#'),'title'=>['en'=>$this->faker->sentence(3)],'structure_verified_status'=>'structure_verified']; }
}

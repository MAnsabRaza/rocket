<?php
namespace Database\Factories\FlinkISO;

use App\Models\IsoCatalogEdition;
use Illuminate\Database\Eloquent\Factories\Factory;

class EditionFactory extends Factory
{
    protected $model = IsoCatalogEdition::class;
    public function definition(): array { return ['standard_id'=>StandardFactory::new(),'version_year'=>2019,'published_date'=>'2019-01-01','status'=>'active']; }
}

<?php
namespace Database\Factories\FlinkISO;

use App\Models\FlinkISO\Record;
use App\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class RecordFactory extends Factory
{
    protected $model = Record::class;
    public function definition(): array
    {
        $standard = StandardFactory::new();
        return ['technical_key'=>(string)Str::uuid(),'module_id'=>ModuleFactory::new(),'standard_id'=>$standard,'edition_id'=>EditionFactory::new()->for($standard),'status'=>'draft','common_department'=>'1','common_process'=>null,'common_created_by'=>User::factory(),'common_created_date'=>now(),'common_version'=>'1','common_risk_level'=>'medium','record_data'=>[]];
    }
}

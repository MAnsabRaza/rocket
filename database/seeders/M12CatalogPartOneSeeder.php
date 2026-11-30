<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class M12CatalogPartOneSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            M12CatalogValidationRulesSeeder::class,
            LookupSetsSeeder::class,
            M11_141_Field_Dictionary_Seeder::class,
        ]);
    }
}

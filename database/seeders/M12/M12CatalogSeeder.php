<?php

namespace Database\Seeders\M12;

use Illuminate\Database\Seeder;

/**
 * M12.2 master catalog seeder. Calls every additive seeder in strict FK order.
 * No existing records are seeded; no production data is touched.
 */
class M12CatalogSeeder extends Seeder
{
    /** Strict FK order (1-17). */
    public const ORDER = [
        StandardSeeder::class,          // 1
        EditionSeeder::class,           // 2
        ClauseSeeder::class,            // 3
        ClauseEquivalenceSeeder::class, // 4
        ModuleSeeder::class,            // 5
        FieldGroupSeeder::class,        // 6
        LookupSetSeeder::class,         // 7
        ValidationRuleSeeder::class,    // 8
        FieldSeeder::class,             // 9
        FieldEditionSeeder::class,      // 10
        FieldRuleSeeder::class,         // 11
        FieldClauseSeeder::class,       // 12
        FieldDependencySeeder::class,   // 13
        JsonSchemaSeeder::class,        // 14
        MappingSeeder::class,           // 15
        CatalogPublishSeeder::class,    // 16
        GreekReservationSeeder::class,  // 17
    ];

    public function run(): void
    {
        M12Seeder::$executionLog = [];
        $this->call(self::ORDER);
    }
}

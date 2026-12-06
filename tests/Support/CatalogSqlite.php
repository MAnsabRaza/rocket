<?php
namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait CatalogSqlite
{
    protected function useIsoCatalogSqlite(): void
    {
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.foreign_key_constraints'=>true]);
        DB::setDefaultConnection('sqlite'); DB::purge('sqlite'); DB::connection('sqlite')->getPdo();
        $base=require base_path('database/migrations/2026_11_29_120000_create_iso_catalog_tables.php'); $base->up();
        $relations=require base_path('database/migrations/2026_12_02_100005_create_iso_catalog_dependencies_and_equivalences.php'); $relations->up();
    }
}

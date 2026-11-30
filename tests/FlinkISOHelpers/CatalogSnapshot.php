<?php
namespace Tests\FlinkISOHelpers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only catalog state snapshot for migration, import, and extensibility regression checks. */
class CatalogSnapshot
{
    private const TABLES=['iso_catalog_standards','iso_catalog_editions','iso_catalog_clauses','iso_catalog_modules','iso_catalog_field_groups','iso_catalog_fields','iso_catalog_lookups','iso_catalog_lookup_values','iso_catalog_validation_rules','iso_catalog_versions'];
    public static function capture(): array
    {
        $snapshot=[];
        foreach (self::TABLES as $table) if (Schema::hasTable($table)) {
            $rows=DB::table($table)->orderBy('id')->get()->map(fn($row)=>(array)$row)->all();
            $snapshot[$table]=$rows;
        }
        return $snapshot;
    }
}

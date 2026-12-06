<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class CatalogClauseEquivalence extends Model { protected $table='iso_catalog_clause_equivalences'; protected $guarded=['id']; protected $casts=['notes'=>'array']; }

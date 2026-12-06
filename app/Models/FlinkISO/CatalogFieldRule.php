<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class CatalogFieldRule extends Model { protected $table='iso_catalog_field_rules'; protected $guarded=['id']; protected $casts=['parameters'=>'array']; }

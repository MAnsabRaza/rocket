<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class CatalogDependency extends Model { protected $table='iso_catalog_dependencies'; protected $guarded=['id']; protected $casts=['parameters'=>'array']; }

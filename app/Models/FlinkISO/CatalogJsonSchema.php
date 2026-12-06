<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class CatalogJsonSchema extends Model { protected $table='iso_catalog_json_schemas'; protected $guarded=['id']; protected $casts=['schema'=>'array']; }

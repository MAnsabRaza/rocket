<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class CatalogLookupSet extends Model { protected $table='iso_catalog_lookup_sets'; protected $guarded=['id']; protected $casts=['is_shared'=>'boolean']; }

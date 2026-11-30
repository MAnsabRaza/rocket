<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class IsoCatalogFieldGroup extends Model
{
    use HasFactory;
    protected $table = 'iso_catalog_field_groups'; protected $guarded = ['id']; protected $casts = ['name' => 'array'];
    public function module() { return $this->belongsTo(IsoCatalogModule::class, 'module_id'); }
    public function fields() { return $this->hasMany(IsoCatalogField::class, 'field_group_id'); }
}

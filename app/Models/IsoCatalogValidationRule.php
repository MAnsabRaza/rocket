<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
class IsoCatalogValidationRule extends Model
{
    protected $table = 'iso_catalog_validation_rules'; protected $guarded = ['id']; protected $casts = ['parameters' => 'array'];
    public function fields() { return $this->belongsToMany(IsoCatalogField::class, 'iso_catalog_field_validation_rules', 'validation_rule_id', 'field_id')->withPivot('parameters'); }
    public function scopeActive($query) { return $query->where('status', 'active'); }
}

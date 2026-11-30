<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class IsoCatalogModule extends Model
{
    use HasFactory;
    protected $table = 'iso_catalog_modules'; protected $guarded = ['id']; protected $casts = ['name' => 'array', 'description' => 'array', 'is_active' => 'boolean'];
    public function fieldGroups() { return $this->hasMany(IsoCatalogFieldGroup::class, 'module_id'); }
    public function scopeActive($query) { return $query->where('is_active', true); }
}

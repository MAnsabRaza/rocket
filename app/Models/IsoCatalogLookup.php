<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class IsoCatalogLookup extends Model
{
    use HasFactory;
    protected $table = 'iso_catalog_lookups'; protected $guarded = ['id']; protected $casts = ['label_key' => 'array', 'is_active' => 'boolean'];
    public function values() { return $this->hasMany(IsoCatalogLookupValue::class, 'lookup_id')->orderBy('sort_order'); }
    public function activeValues() { return $this->values()->where('is_active', true); }
    public function scopeActive($query) { return $query->where('is_active', true); }
}

<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class IsoCatalogStandard extends Model
{
    use HasFactory;
    protected $table = 'iso_catalog_standards'; protected $guarded = ['id']; protected $casts = ['is_active' => 'boolean'];
    public function editions() { return $this->hasMany(IsoCatalogEdition::class, 'standard_id'); }
    public function scopeActive($query) { return $query->where('is_active', true); }
}

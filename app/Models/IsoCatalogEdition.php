<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class IsoCatalogEdition extends Model
{
    use HasFactory;
    protected $table = 'iso_catalog_editions'; protected $guarded = ['id']; protected $casts = ['published_date' => 'date'];
    public function standard() { return $this->belongsTo(IsoCatalogStandard::class, 'standard_id'); }
    public function clauses() { return $this->hasMany(IsoCatalogClause::class, 'edition_id'); }
    public function fields() { return $this->belongsToMany(IsoCatalogField::class, 'iso_catalog_field_editions', 'edition_id', 'field_id'); }
    public function scopeActive($query) { return $query->where('status', 'active'); }
}

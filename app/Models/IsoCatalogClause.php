<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class IsoCatalogClause extends Model
{
    use HasFactory;
    protected $table = 'iso_catalog_clauses'; protected $guarded = ['id']; protected $casts = ['title' => 'array'];
    public function edition() { return $this->belongsTo(IsoCatalogEdition::class, 'edition_id'); }
    public function fields() { return $this->belongsToMany(IsoCatalogField::class, 'iso_catalog_field_clauses', 'clause_id', 'field_id'); }
    public function equivalents() { return $this->belongsToMany(self::class, 'iso_catalog_clause_equivalences', 'source_clause_id', 'target_clause_id')->withPivot(['equivalence_type', 'notes'])->withTimestamps(); }
    public function equivalentTo() { return $this->belongsToMany(self::class, 'iso_catalog_clause_equivalences', 'target_clause_id', 'source_clause_id')->withPivot(['equivalence_type', 'notes'])->withTimestamps(); }
}

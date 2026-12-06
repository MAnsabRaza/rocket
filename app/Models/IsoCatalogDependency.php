<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * M12.8 model for the declarative `iso_catalog_dependencies` table created in
 * M12.2. Separate from the legacy `iso_catalog_field_dependencies` pivot.
 */
class IsoCatalogDependency extends Model
{
    protected $table = 'iso_catalog_dependencies';
    protected $guarded = ['id'];
    protected $casts = ['parameters' => 'array'];

    public function sourceField()
    {
        return $this->belongsTo(IsoCatalogField::class, 'source_field_id');
    }

    public function targetField()
    {
        return $this->belongsTo(IsoCatalogField::class, 'target_field_id');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}

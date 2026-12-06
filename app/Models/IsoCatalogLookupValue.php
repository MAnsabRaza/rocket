<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class IsoCatalogLookupValue extends Model
{
    use HasFactory;
    protected $table = 'iso_catalog_lookup_values'; protected $guarded = ['id']; protected $casts = ['label_key' => 'array', 'is_active' => 'boolean'];
    protected static function booted(): void
    {
        static::deleting(fn () => throw new \DomainException('Lookup values are deactivated, never hard-deleted.'));
    }
    public function lookup() { return $this->belongsTo(IsoCatalogLookup::class, 'lookup_id'); }
    public function scopeActive($query) { return $query->where('is_active', true); }
}

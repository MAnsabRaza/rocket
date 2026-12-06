<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class IsoCatalogField extends Model
{
    use HasFactory;
    protected $table = 'iso_catalog_fields'; protected $guarded = ['id'];
    protected $casts = ['validation_parameters' => 'array', 'locale_coverage' => 'array', 'rtl_rendering' => 'boolean'];
    protected static function booted(): void
    {
        static::saving(function (self $field): void {
            if ($field->exists && ($field->isDirty('technical_key') || $field->isDirty('import_export_key'))
                && ($field->published_once || ($field->introduced_in_version_id && \App\Models\IsoCatalogVersion::whereKey($field->introduced_in_version_id)->where('status','published')->exists()))) {
                throw new \DomainException('Published catalog field keys cannot be renamed; retire the field and add a new key.');
            }
            if ($field->exists && $field->isDirty('status')) {
                $allowed = ['draft'=>['active','retired'], 'proposed'=>['active','retired'], 'active'=>['retired'], 'retired'=>[]];
                if (!in_array($field->status, $allowed[$field->getOriginal('status')] ?? [], true)) throw new \DomainException('Invalid catalog field status transition.');
            }
        });
        static::deleting(fn () => throw new \DomainException('Catalog fields are retired, never deleted.'));
    }
    public function fieldGroup() { return $this->belongsTo(IsoCatalogFieldGroup::class, 'field_group_id'); }
    public function editions() { return $this->belongsToMany(IsoCatalogEdition::class, 'iso_catalog_field_editions', 'field_id', 'edition_id'); }
    public function clauses() { return $this->belongsToMany(IsoCatalogClause::class, 'iso_catalog_field_clauses', 'field_id', 'clause_id'); }
    public function validationRules() { return $this->belongsToMany(IsoCatalogValidationRule::class, 'iso_catalog_field_validation_rules', 'field_id', 'validation_rule_id')->withPivot('parameters'); }
    public function dependencies() { return $this->belongsToMany(self::class, 'iso_catalog_field_dependencies', 'field_id', 'depends_on_field_id')->withPivot(['id', 'dependency_type', 'expression', 'parameters'])->withTimestamps(); }
    public function dependedOnBy() { return $this->belongsToMany(self::class, 'iso_catalog_field_dependencies', 'depends_on_field_id', 'field_id')->withPivot(['id', 'dependency_type', 'expression', 'parameters'])->withTimestamps(); }
    public function lookup() { return $this->belongsTo(IsoCatalogLookup::class, 'lookup_key', 'technical_key'); }
    public function scopeActive($query) { return $query->where('status', 'active'); }
    public function isProtected(): bool { return in_array($this->write_policy ?? 'ordinary', ['workflow_only','system_only'], true); }
    public function scopeForModule($query, string $module) { return $query->where(function ($q) use ($module) { $q->where('module_key', $module)->orWhere('module_key', 'ALL'); }); }
}

<?php

namespace App\Models;

use App\Services\IsoOverlay\ImmutableVersionException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * An item can only be created, changed or removed while its version is a draft.
 */
class IsoOverlayItem extends Model
{
    protected $table = 'iso_overlay_items';

    protected $guarded = ['id'];

    protected $casts = [
        'label' => 'array',
        'data' => 'array',
        'library_snapshot' => 'array',
        'sort_order' => 'integer',
    ];

    protected static function booted()
    {
        $guard = function (IsoOverlayItem $item) {
            $versionId = $item->getOriginal('version_id') ?? $item->version_id;
            $status = IsoOverlayVersion::query()->whereKey($versionId)->value('status');

            if ($status !== IsoOverlayVersion::DRAFT) {
                throw new ImmutableVersionException("Items of version {$versionId} cannot be changed (status: " . ($status ?? 'missing') . ').');
            }

            // Coordinate reference creation with M9's batch rollback. Rollback
            // locks this library row before checking for refs and soft-deleting
            // it; writers lock the same row and fail if rollback deleted or
            // deactivated it first.
            if ($item->ref_source === 'library' && $item->ref_table && $item->ref_id) {
                $allowed = [
                    'iso_content_workflows',
                    'iso_content_checklists',
                    'iso_content_kpis',
                    'iso_content_risks',
                    'iso_content_forms',
                ];
                if (!in_array($item->ref_table, $allowed, true) || !ctype_digit((string)$item->ref_id)) {
                    throw new ImmutableVersionException('The library reference target is invalid.');
                }
                $libraryRecord = DB::table($item->ref_table)->where('id', $item->ref_id)
                    ->whereNull('deleted_at')->where('is_active', true)->lockForUpdate()->first();
                if (!$libraryRecord) {
                    throw new ImmutableVersionException('The library reference is inactive, deleted, or unavailable.');
                }
            }

            if ($item->exists && $item->isDirty('version_id')) {
                throw new ImmutableVersionException('An item cannot be moved to another version.');
            }
        };

        static::saving($guard);
        static::deleting($guard);
    }

    public function version()
    {
        return $this->belongsTo(IsoOverlayVersion::class, 'version_id');
    }

    public function localizedLabel(?string $locale = null): ?string
    {
        return IsoOverlay::pickLocale($this->label, $locale);
    }
}

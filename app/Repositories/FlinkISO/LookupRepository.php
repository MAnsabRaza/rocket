<?php
namespace App\Repositories\FlinkISO;

use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use App\Models\FlinkISO\IsoAuditLog;
use App\Repositories\FlinkISO\Contracts\LookupRepositoryInterface;
use App\Services\IsoCatalog\CatalogCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LookupRepository implements LookupRepositoryInterface
{
    public function __construct(private CatalogCache $cache) {}
    public function activeValues(string $setKey, ?string $locale = null): Collection
    {
        return $this->cache->remember('lookups.'.strtolower($setKey).'.'.($locale ?? 'en'), function () use ($setKey) {
            $lookup = IsoCatalogLookup::where('technical_key', $setKey)->first();
            return $lookup ? $lookup->values()->where('is_active', true)->orderBy('sort_order')->get() : collect();
        });
    }
    public function sets(): Collection { return IsoCatalogLookup::orderBy('technical_key')->get(); }
    public function deactivateValue(int $id, int $actorId): void
    {
        DB::transaction(function () use ($id, $actorId) {
            $value = IsoCatalogLookupValue::whereKey($id)->lockForUpdate()->firstOrFail();
            if (!$value->is_active) return;
            $before = $value->only(['is_active','sort_order','label_key']);
            $value->is_active = false; $value->save();
            IsoAuditLog::create(['actor_id'=>$actorId,'event'=>'lookup.value.deactivated','auditable_type'=>IsoCatalogLookupValue::class,'auditable_id'=>$id,'before_state'=>$before,'after_state'=>$value->only(['is_active','sort_order','label_key']),'created_at'=>now()]);
            $this->cache->bump();
        });
    }
}

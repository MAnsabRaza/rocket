<?php
namespace App\Repositories\FlinkISO;

use App\Models\FlinkISO\IsoAuditLog;
use App\Models\IsoCatalogField;
use App\Repositories\FlinkISO\Contracts\FieldRepositoryInterface;
use App\Services\IsoCatalog\CatalogCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class FieldRepository implements FieldRepositoryInterface
{
    public function __construct(private CatalogCache $cache) {}
    public function forModuleEdition(int $moduleId,int $editionId,?int $catalogVersionId=null): Collection
    {
        return $this->cache->remember("fields.{$moduleId}.{$editionId}.".($catalogVersionId ?? 'current'),fn()=>IsoCatalogField::active()->where(fn($q)=>$q->where('module_id',$moduleId)->orWhereNull('module_id'))->where(fn($q)=>$q->whereNull('edition_applicability')->orWhereJsonContains('edition_applicability',$editionId))->orderBy('display_order')->get());
    }
    public function findByKey(string $technicalKey): ?IsoCatalogField { return IsoCatalogField::where('technical_key',$technicalKey)->first(); }
    public function commonFields(): Collection { return IsoCatalogField::active()->whereNull('module_id')->orderBy('display_order')->get(); }
    public function updateDefinition(int $id,array $attributes,int $actorId): IsoCatalogField
    {
        Gate::authorize('admin_iso_catalog_manage');
        return DB::transaction(function()use($id,$attributes,$actorId){
            $field=IsoCatalogField::whereKey($id)->lockForUpdate()->firstOrFail(); $before=$field->getOriginal();
            $field->fill($attributes); $field->version=(int)$field->version+1; $field->updated_by=$actorId; $field->save();
            if ($field->audit_required ?? true) IsoAuditLog::create(['actor_id'=>$actorId,'event'=>'catalog.field.updated','auditable_type'=>IsoCatalogField::class,'auditable_id'=>$id,'before_state'=>$before,'after_state'=>$field->getAttributes(),'created_at'=>now()]);
            $this->cache->bump(); return $field->fresh();
        });
    }
    public function retire(int $id,int $actorId): void
    {
        Gate::authorize('admin_iso_catalog_manage');
        DB::transaction(function()use($id,$actorId){$f=IsoCatalogField::whereKey($id)->lockForUpdate()->firstOrFail();$before=['status'=>$f->status];$f->status='retired';$f->retired_at=now();$f->updated_by=$actorId;$f->save();if($f->audit_required??true)IsoAuditLog::create(['actor_id'=>$actorId,'event'=>'catalog.field.retired','auditable_type'=>IsoCatalogField::class,'auditable_id'=>$id,'before_state'=>$before,'after_state'=>['status'=>'retired'],'created_at'=>now()]);$this->cache->bump();});
    }
}

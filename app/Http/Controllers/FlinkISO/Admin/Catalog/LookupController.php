<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Requests\FlinkISO\Admin\Catalog\StoreLookupRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateLookupRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\StoreLookupValueRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateLookupValueRequest;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use Illuminate\Http\Request;

class LookupController extends CatalogResourceController
{
    protected string $entity = 'lookups';
    protected string $viewKey = 'lookups';
    protected string $titleKey = 'flinkiso_catalog.lookups';
    protected string $routeKey = 'admin.flinkiso.catalog.lookups';
    protected string $identity = 'technical_key';
    protected array $fields = [
        ['name' => 'technical_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.technical_key'],
        ['name' => 'label_key', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.label_key'],
        ['name' => 'version', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.version'],
        ['name' => 'is_active', 'type' => 'checkbox', 'label' => 'flinkiso_catalog.field_labels.is_active'],
    ];
    protected array $columns = ['technical_key', 'label_key', 'version', 'is_active'];

    public function store(StoreLookupRequest $request) { return $this->storeEntity($request); }
    public function update(UpdateLookupRequest $request, int $id) { return $this->updateEntity($request, $id); }

    public function values(int $lookup)
    {
        $this->authorize('admin_iso_catalog_list');
        $record = IsoCatalogLookup::with('values')->findOrFail($lookup);
        return request()->expectsJson() ? response()->json($record->values) : view('flinkiso.admin.catalog.lookups.values', compact('record'));
    }

    public function storeValue(StoreLookupValueRequest $request, int $lookup)
    {
        $this->authorize('admin_iso_catalog_manage');
        IsoCatalogLookup::findOrFail($lookup);
        $data = $request->validated(); $data['lookup_id'] = $lookup;
        $value = $this->catalog->createEntity('lookup-values', $data);
        return $request->expectsJson() ? response()->json(['data' => $value], 201) : back()->with('success', __('flinkiso_catalog.created'));
    }

    public function updateValue(UpdateLookupValueRequest $request, int $lookup, int $value)
    {
        $this->authorize('admin_iso_catalog_manage');
        IsoCatalogLookupValue::where('lookup_id', $lookup)->findOrFail($value);
        $data = $request->validated(); $data['lookup_id'] = $lookup;
        $saved = $this->catalog->updateEntity('lookup-values', $value, $data);
        return $request->expectsJson() ? response()->json(['data' => $saved]) : back()->with('success', __('flinkiso_catalog.updated'));
    }

    public function destroyValue(int $lookup, int $value)
    {
        $this->authorize('admin_iso_catalog_manage');
        $entry = IsoCatalogLookupValue::where('lookup_id', $lookup)->findOrFail($value);
        $entry->is_active = false; $entry->save();
        return request()->expectsJson() ? response()->json(['message' => __('flinkiso_catalog.deactivated')]) : back()->with('success', __('flinkiso_catalog.deactivated'));
    }
}

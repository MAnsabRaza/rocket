<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Requests\FlinkISO\Admin\Catalog\StoreStandardRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateStandardRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\PublishStandardRequest;
use App\User;
use Illuminate\Http\Request;

class StandardController extends CatalogResourceController
{
    protected string $entity = 'standards';
    protected string $viewKey = 'standards';
    protected string $titleKey = 'flinkiso_catalog.standards';
    protected string $routeKey = 'admin.flinkiso.catalog.standards';
    protected string $identity = 'code';
    protected array $fields = [
        ['name' => 'code', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.code'],
        ['name' => 'title', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.title'],
        ['name' => 'is_active', 'type' => 'checkbox', 'label' => 'flinkiso_catalog.field_labels.is_active'],
    ];
    protected array $columns = ['code', 'title', 'is_active'];

    public function store(StoreStandardRequest $request) { return $this->storeEntity($request); }
    public function update(UpdateStandardRequest $request, int $id) { return $this->updateEntity($request, $id); }

    public function publish(PublishStandardRequest $request, int $standard)
    {
        $this->authorize('admin_iso_catalog_publish');
        $version = $this->catalog->publishCatalog($standard, $request->user(), User::findOrFail($request->validated('confirmed_by')));
        if ($request->expectsJson()) return response()->json(['data' => $version], 201);
        return redirect()->route($this->routeKey . '.show', $standard)->with('success', __('flinkiso_catalog.published'));
    }
}

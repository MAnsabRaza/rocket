<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Requests\FlinkISO\Admin\Catalog\StoreModuleRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateModuleRequest;

class ModuleController extends CatalogResourceController
{
    protected string $entity = 'modules';
    protected string $viewKey = 'modules';
    protected string $titleKey = 'flinkiso_catalog.modules';
    protected string $routeKey = 'admin.flinkiso.catalog.modules';
    protected string $identity = 'technical_key';
    protected array $fields = [
        ['name' => 'technical_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.technical_key'],
        ['name' => 'name', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.name'],
        ['name' => 'description', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.description'],
        ['name' => 'is_active', 'type' => 'checkbox', 'label' => 'flinkiso_catalog.field_labels.is_active'],
    ];
    protected array $columns = ['technical_key', 'name', 'is_active'];

    public function store(StoreModuleRequest $request) { return $this->storeEntity($request); }
    public function update(UpdateModuleRequest $request, int $id) { return $this->updateEntity($request, $id); }
}

<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Requests\FlinkISO\Admin\Catalog\StoreFieldGroupRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateFieldGroupRequest;

class FieldGroupController extends CatalogResourceController
{
    protected string $entity = 'field-groups';
    protected string $viewKey = 'field-groups';
    protected string $titleKey = 'flinkiso_catalog.field_groups';
    protected string $routeKey = 'admin.flinkiso.catalog.field-groups';
    protected string $identity = 'technical_key';
    protected array $fields = [
        ['name' => 'technical_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.technical_key'],
        ['name' => 'module_id', 'type' => 'select', 'options' => 'modules', 'label' => 'flinkiso_catalog.field_labels.module_id'],
        ['name' => 'name', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.name'],
        ['name' => 'display_order', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.display_order'],
    ];
    protected array $columns = ['technical_key', 'module_id', 'name', 'display_order'];

    public function store(StoreFieldGroupRequest $request) { return $this->storeEntity($request); }
    public function update(UpdateFieldGroupRequest $request, int $id) { return $this->updateEntity($request, $id); }
}

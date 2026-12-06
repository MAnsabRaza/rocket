<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Requests\FlinkISO\Admin\Catalog\StoreEditionRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateEditionRequest;

class EditionController extends CatalogResourceController
{
    protected string $entity = 'editions';
    protected string $viewKey = 'editions';
    protected string $titleKey = 'flinkiso_catalog.editions';
    protected string $routeKey = 'admin.flinkiso.catalog.editions';
    protected string $identity = 'version_year';
    protected array $fields = [
        ['name' => 'standard_id', 'type' => 'select', 'options' => 'standards', 'label' => 'flinkiso_catalog.field_labels.standard_id'],
        ['name' => 'version_year', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.version_year'],
        ['name' => 'published_date', 'type' => 'date', 'label' => 'flinkiso_catalog.field_labels.published_date'],
        ['name' => 'status', 'type' => 'select', 'options' => 'edition_status', 'label' => 'flinkiso_catalog.field_labels.status'],
    ];
    protected array $columns = ['standard_id', 'version_year', 'published_date', 'status'];

    public function store(StoreEditionRequest $request) { return $this->storeEntity($request); }
    public function update(UpdateEditionRequest $request, int $id) { return $this->updateEntity($request, $id); }
}

<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Requests\FlinkISO\Admin\Catalog\StoreValidationRuleRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateValidationRuleRequest;

class ValidationRuleController extends CatalogResourceController
{
    protected string $entity = 'validation-rules';
    protected string $viewKey = 'validation-rules';
    protected string $titleKey = 'flinkiso_catalog.validation_rules';
    protected string $routeKey = 'admin.flinkiso.catalog.validation-rules';
    protected string $identity = 'rule_id';
    protected array $fields = [
        ['name' => 'rule_id', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.rule_id'],
        ['name' => 'rule_type', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.rule_type'],
        ['name' => 'description', 'type' => 'textarea', 'label' => 'flinkiso_catalog.field_labels.description'],
        ['name' => 'default_message_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.default_message_key'],
        ['name' => 'parameters', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.parameters'],
        ['name' => 'status', 'type' => 'select', 'options' => 'rule_status', 'label' => 'flinkiso_catalog.field_labels.status'],
    ];
    protected array $columns = ['rule_id', 'rule_type', 'description', 'status'];

    public function store(StoreValidationRuleRequest $request) { return $this->storeEntity($request); }
    public function update(UpdateValidationRuleRequest $request, int $id) { return $this->updateEntity($request, $id); }
}

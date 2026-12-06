<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateValidationRuleRequest extends CatalogAdminRequest
{
    protected string $entity = 'validation-rules';
    protected bool $updating = true;
}

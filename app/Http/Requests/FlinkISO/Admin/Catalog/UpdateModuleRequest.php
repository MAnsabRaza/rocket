<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateModuleRequest extends CatalogAdminRequest
{
    protected string $entity = 'modules';
    protected bool $updating = true;
}

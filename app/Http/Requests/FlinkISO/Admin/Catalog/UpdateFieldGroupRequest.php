<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateFieldGroupRequest extends CatalogAdminRequest
{
    protected string $entity = 'field-groups';
    protected bool $updating = true;
}

<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateFieldRequest extends CatalogAdminRequest
{
    protected string $entity = 'fields';
    protected bool $updating = true;
}

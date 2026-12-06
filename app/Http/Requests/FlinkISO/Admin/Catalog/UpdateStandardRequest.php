<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateStandardRequest extends CatalogAdminRequest
{
    protected string $entity = 'standards';
    protected bool $updating = true;
}

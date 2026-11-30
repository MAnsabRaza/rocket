<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateLookupValueRequest extends CatalogAdminRequest
{
    protected string $entity = 'lookup-values';
    protected bool $updating = true;
}

<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateLookupRequest extends CatalogAdminRequest
{
    protected string $entity = 'lookups';
    protected bool $updating = true;
}

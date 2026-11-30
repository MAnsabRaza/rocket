<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateEditionRequest extends CatalogAdminRequest
{
    protected string $entity = 'editions';
    protected bool $updating = true;
}

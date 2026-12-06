<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

class UpdateClauseRequest extends CatalogAdminRequest
{
    protected string $entity = 'clauses';
    protected bool $updating = true;
}

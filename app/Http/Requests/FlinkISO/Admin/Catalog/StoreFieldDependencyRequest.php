<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreFieldDependencyRequest extends FormRequest
{
    public function authorize(): bool { return Gate::allows('admin_iso_catalog_manage'); }
    public function rules(): array
    {
        return ['depends_on_field_id' => ['required', 'integer', 'exists:iso_catalog_fields,id'], 'dependency_type' => ['required', 'in:required_when,visible_when,excludes'], 'expression' => ['required', 'string', 'max:255', 'regex:/^(status_in|module_in|[a-z][a-z0-9_]*_in|required_unless_set|set_together)\([A-Za-z0-9_., -]+\)$/'], 'parameters' => ['nullable', 'array']];
    }
}

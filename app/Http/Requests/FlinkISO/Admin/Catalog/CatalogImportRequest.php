<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class CatalogImportRequest extends FormRequest
{
    public function authorize(): bool { return Gate::allows('admin_iso_catalog_import_export'); }
    public function rules(): array { return ['file' => ['required', 'file', 'max:10240', 'mimes:csv,xlsx']]; }
}

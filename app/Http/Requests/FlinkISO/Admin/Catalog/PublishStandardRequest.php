<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class PublishStandardRequest extends FormRequest
{
    public function authorize(): bool { return Gate::allows('admin_iso_catalog_publish'); }
    public function rules(): array { return ['confirmed_by' => ['required', 'integer', 'exists:users,id']]; }
}

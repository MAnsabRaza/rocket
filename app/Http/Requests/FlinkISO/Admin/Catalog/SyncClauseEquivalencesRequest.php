<?php

namespace App\Http\Requests\FlinkISO\Admin\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SyncClauseEquivalencesRequest extends FormRequest
{
    public function authorize(): bool { return Gate::allows('admin_iso_catalog_manage'); }
    public function rules(): array
    {
        return ['equivalences' => ['sometimes', 'array'], 'equivalences.*.target_clause_id' => ['required', 'integer', 'exists:iso_catalog_clauses,id'], 'equivalences.*.equivalence_type' => ['required', 'in:equivalent,partial,broader,narrower'], 'equivalences.*.notes' => ['nullable', 'string', 'max:2000']];
    }
}

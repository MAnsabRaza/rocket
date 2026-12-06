<?php

namespace App\Http\Requests\FlinkISO;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Services\FlinkISO\DynamicForm\ValidationMapper;
use App\Services\IsoCatalog\ValidationEngine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Dynamic M12.3 FormRequest. Reads `iso_catalog_fields` + `validationRules` +
 * `validation_parameters` for the module/edition and applies declarative rules.
 * No arbitrary code. Protected (`system_only` / `workflow_only`) fields are
 * stripped from user input before validation.
 */
class RecordValidationRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (!$this->user()) return false;
        return Gate::forUser($this->user())->allows('admin_iso_records_manage');
    }

    public function rules(): array
    {
        $rules = [
            'module_id' => 'required|integer|exists:iso_catalog_modules,id',
            'edition_id' => 'required|integer|exists:iso_catalog_editions,id',
            'record_id' => 'nullable|integer|exists:iso_records,id',
            'record_data' => 'nullable|array',
            'common_department' => 'nullable',
            'common_process' => 'nullable',
            'common_responsible_person' => 'nullable|integer',
            'common_due_date' => 'nullable|date',
            'common_effective_date' => 'nullable|date',
            'common_expiry_date' => 'nullable|date',
            'common_risk_level' => 'nullable|string|max:50',
            'common_version' => 'nullable|string|max:20',
        ];

        $moduleKey = $this->moduleKey();
        $recordData = (array) $this->input('record_data', []);
        $data = array_merge($recordData, $this->commonData());
        $mapper = app(ValidationMapper::class);

        foreach ($this->fields() as $field) {
            if ($field->isProtected()) continue;
            foreach ($mapper->rulesFor($field, $data, $moduleKey, 'record_data.') as $key => $fieldRules) $rules[$key] = $fieldRules;
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'record_data.common_expiry_date.after_or_equal' => __('flinkiso.validation.date_order'),
            'record_data.common_approval_date.required' => __('flinkiso.validation.required'),
            'record_data.*.required' => __('flinkiso.validation.required'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $record = $this->record();
        $moduleKey = $this->moduleKey();

        // Server owns system/workflow fields; crafted POST cannot override.
        $protected = ['common_created_by', 'common_created_date', 'common_status', 'common_approved_by', 'common_approval_date', 'common_reviewed_by', 'common_review_date'];
        foreach ($this->fields() as $field) if ($field->isProtected()) $protected[] = $field->technical_key;
        $protected = array_unique($protected);

        $recordData = (array) $this->input('record_data', []);
        foreach ($protected as $key) unset($recordData[$key]);

        $merge = ['record_data' => $recordData];
        foreach ($protected as $key) $this->offsetUnset($key);

        // Authenticated user + system values are set server-side.
        $merge['common_created_by'] = $this->user()?->getAuthIdentifier();
        $merge['common_created_date'] = now()->toDateTimeString();
        $merge['common_status'] = $record?->status ?? 'draft';
        if ($record) {
            $merge['common_approved_by'] = $record->common_approved_by;
            $merge['common_approval_date'] = optional($record->common_approval_date)->toDateString();
            $merge['common_reviewed_by'] = $record->common_reviewed_by;
            $merge['common_review_date'] = optional($record->common_review_date)->toDateString();
        }
        $this->merge($merge);
    }

    public function withValidator(\Illuminate\Contracts\Validation\Validator $validator): void
    {
        $validator->after(function ($validator) {
            $moduleKey = $this->moduleKey();
            try {
                app(ValidationEngine::class)->validate(
                    $this->dataForCatalogEngine(),
                    $this->fields(),
                    $moduleKey,
                    $this->recordId()
                );
            } catch (ValidationException $e) {
                foreach ($e->errors() as $key => $messages) {
                    foreach ((array) $messages as $message) $validator->errors()->add((string) $key, (string) $message);
                }
            }
        });
    }

    /** @return array<int, IsoCatalogField> */
    public function fields(): array
    {
        $moduleId = (int) ($this->input('module_id') ?? $this->record()?->module_id ?? 0);
        if (!$moduleId || !IsoCatalogModule::whereKey($moduleId)->exists()) return [];
        $editionId = (int) ($this->input('edition_id') ?? $this->record()?->edition_id ?? 0);
        return app(\App\Services\FlinkISO\DynamicForm\CatalogSchemaService::class)->fieldsForModule($moduleId, $editionId ?: $this->firstEditionId($moduleId), null);
    }

    public function moduleKey(): ?string
    {
        $moduleId = (int) ($this->input('module_id') ?? $this->record()?->module_id ?? 0);
        return IsoCatalogModule::whereKey($moduleId)->value('technical_key');
    }

    public function recordId(): ?int
    {
        $id = $this->input('record_id') ?? $this->record()?->id;
        return $id ? (int) $id : null;
    }

    public function record(): ?Record
    {
        $id = $this->input('record_id');
        return $id ? Record::find((int) $id) : null;
    }

    /** @return array<string, mixed> */
    public function commonData(): array
    {
        return array_filter([
            'common_department' => $this->input('common_department'),
            'common_process' => $this->input('common_process'),
            'common_responsible_person' => $this->input('common_responsible_person'),
            'common_due_date' => $this->input('common_due_date'),
            'common_effective_date' => $this->input('common_effective_date'),
            'common_expiry_date' => $this->input('common_expiry_date'),
            'common_risk_level' => $this->input('common_risk_level'),
            'common_version' => $this->input('common_version', '1'),
            'common_created_by' => $this->input('common_created_by'),
            'common_created_date' => $this->input('common_created_date'),
            'common_status' => $this->input('common_status'),
            'common_approved_by' => $this->input('common_approved_by'),
            'common_approval_date' => $this->input('common_approval_date'),
            'common_reviewed_by' => $this->input('common_reviewed_by'),
            'common_review_date' => $this->input('common_review_date'),
        ], fn ($value) => $value !== null);
    }

    /** @return array<string, mixed> */
    public function dataForCatalogEngine(): array
    {
        $record = $this->record();
        $common = array_merge($record?->only([
            'common_department', 'common_process', 'common_responsible_person', 'common_created_by', 'common_created_date',
            'common_approved_by', 'common_approval_date', 'common_effective_date', 'common_expiry_date', 'common_due_date', 'common_version', 'common_risk_level',
        ]) ?? [], $this->commonData());
        $common['common_status'] = $this->input('common_status', $record?->status ?? 'draft');
        $common['common_created_by'] = $this->user()?->getAuthIdentifier() ?? $common['common_created_by'] ?? null;
        return array_merge((array) $this->input('record_data', []), array_merge($record?->record_data ?? [], $common), $this->commonData(), [
            'common_created_by' => $this->user()?->getAuthIdentifier() ?? $common['common_created_by'] ?? null,
            'common_status' => $common['common_status'],
        ]);
    }

    private function firstEditionId(int $moduleId): int
    {
        $editionId = (int) ($this->input('edition_id') ?? 0);
        if ($editionId) return $editionId;
        // `edition_id` is required by rules; fall back to any active edition for rendering.
        return (int) IsoCatalogEdition::where('status', 'active')->orderBy('id')->value('id');
    }
}

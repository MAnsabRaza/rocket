<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LookupSetController extends CatalogAdminController
{
    protected string $entity = 'lookup-sets';
    protected string $modelClass = IsoCatalogLookup::class;
    protected string $routeName = 'iso-catalog.admin.lookup-sets';
    protected string $singular = 'lookup_set';
    protected string $titleKey = 'flinkiso_catalog.lookups';
    protected array $columns = ['technical_key', 'label_key', 'version', 'is_active'];
    protected array $searchable = ['technical_key'];
    protected array $filterable = ['is_active'];
    protected array $showRelations = ['values'];
    protected array $jsonFields = ['label_key'];
    protected array $fields = [
        ['name' => 'technical_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.technical_key', 'required' => true, 'identity' => true],
        ['name' => 'label_key', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.label_key', 'required' => true],
        ['name' => 'version', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.version'],
        ['name' => 'is_active', 'type' => 'checkbox', 'label' => 'flinkiso_catalog.field_labels.is_active'],
    ];

    protected function rules(?Model $record): array
    {
        $identity = $record
            ? ['prohibited']
            : ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/', Rule::unique('iso_catalog_lookups', 'technical_key')];

        return [
            'technical_key' => $identity,
            'label_key' => ['required', 'array'],
            'label_key.en' => ['required', 'string', 'max:190'],
            'label_key.*' => ['nullable', 'string', 'max:190'],
            'version' => ['sometimes', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
            'values' => ['sometimes', 'array'],
            'values.*.value_key' => ['required', 'string', 'max:100', 'distinct'],
            'values.*.label_key' => ['required', 'array'],
            'values.*.label_key.en' => ['required', 'string', 'max:190'],
            'values.*.sort_order' => ['sometimes', 'integer', 'min:0'],
            'values.*.is_active' => ['sometimes', 'boolean'],
        ];
    }

    protected function defaults(): array
    {
        return ['is_active' => true, 'version' => 1, 'label_key' => ['en' => '']];
    }

    protected function prepareData(array $data, ?Model $record): array
    {
        if (array_key_exists('is_active', $data)) $data['is_active'] = (bool) $data['is_active'];
        unset($data['values']);
        return $data;
    }

    protected function afterSave(Model $record, array $requestData, bool $created): void
    {
        if (array_key_exists('values', $requestData) && is_array($requestData['values'])) {
            foreach ($requestData['values'] as $value) {
                if (!is_array($value) || empty($value['value_key'])) continue;
                IsoCatalogLookupValue::updateOrCreate(
                    ['lookup_id' => $record->getKey(), 'value_key' => (string) $value['value_key']],
                    [
                        'label_key' => $value['label_key'] ?? ['en' => (string) $value['value_key']],
                        'sort_order' => (int) ($value['sort_order'] ?? 0),
                        'is_active' => (bool) ($value['is_active'] ?? true),
                    ]
                );
            }
        }

        // Keep the M12.1 lookup_sets mirror in step with the runtime lookup.
        DB::table('iso_catalog_lookup_sets')->updateOrInsert(
            ['set_key' => $record->technical_key],
            [
                'label_en' => (string) ($record->label_key['en'] ?? $record->technical_key),
                'label_key' => (string) $record->technical_key,
                'version' => (int) $record->version,
                'is_active' => (bool) $record->is_active,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    public function storeValue(Request $request, int $lookupSet)
    {
        $this->authorize('admin_iso_catalog_manage');
        $lookup = IsoCatalogLookup::findOrFail($lookupSet);
        $data = $request->validate([
            'value_key' => ['required', 'string', 'max:100', Rule::unique('iso_catalog_lookup_values', 'value_key')->where(fn ($q) => $q->where('lookup_id', $lookup->id))],
            'label_key' => ['required', 'array'],
            'label_key.en' => ['required', 'string', 'max:190'],
            'label_key.*' => ['nullable', 'string', 'max:190'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['lookup_id'] = $lookup->id;
        $value = IsoCatalogLookupValue::create($data);

        if ($request->expectsJson()) return response()->json(['data' => $value], 201);
        return back()->with('success', __('flinkiso_catalog.created'));
    }

    public function updateValue(Request $request, int $lookupSet, int $value)
    {
        $this->authorize('admin_iso_catalog_manage');
        $lookup = IsoCatalogLookup::findOrFail($lookupSet);
        $record = IsoCatalogLookupValue::where('lookup_id', $lookup->id)->findOrFail($value);
        $data = $request->validate([
            'label_key' => ['sometimes', 'array'],
            'label_key.en' => ['sometimes', 'string', 'max:190'],
            'label_key.*' => ['nullable', 'string', 'max:190'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $record->fill($data)->save();

        if ($request->expectsJson()) return response()->json(['data' => $record->fresh()]);
        return back()->with('success', __('flinkiso_catalog.updated'));
    }

    public function destroyValue(Request $request, int $lookupSet, int $value)
    {
        $this->authorize('admin_iso_catalog_manage');
        $lookup = IsoCatalogLookup::findOrFail($lookupSet);
        $record = IsoCatalogLookupValue::where('lookup_id', $lookup->id)->findOrFail($value);
        $record->is_active = false;
        $record->save();

        if ($request->expectsJson()) return response()->json(['deactivated' => true]);
        return back()->with('success', __('flinkiso_catalog.deactivated'));
    }

    protected function deleteRecord(Model $record): void
    {
        if (IsoCatalogField::where('lookup_key', $record->technical_key)->exists()) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.delete_has_dependencies')]);
        }
        DB::transaction(function () use ($record) {
            DB::table('iso_catalog_lookup_sets')->where('set_key', $record->technical_key)->delete();
            $record->delete();
        });
    }
}

<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Requests\FlinkISO\Admin\Catalog\StoreFieldRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\UpdateFieldRequest;
use App\Http\Requests\FlinkISO\Admin\Catalog\StoreFieldDependencyRequest;
use App\Models\IsoCatalogField;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FieldController extends CatalogResourceController
{
    protected string $entity = 'fields';
    protected string $viewKey = 'fields';
    protected string $titleKey = 'flinkiso_catalog.fields';
    protected string $routeKey = 'admin.flinkiso.catalog.fields';
    protected string $identity = 'technical_key';
    protected array $fields = [
        ['name' => 'technical_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.technical_key'],
        ['name' => 'label_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.label_key'],
        ['name' => 'field_group_id', 'type' => 'select', 'options' => 'field_groups', 'label' => 'flinkiso_catalog.field_labels.field_group_id'],
        ['name' => 'data_type', 'type' => 'select', 'options' => 'data_types', 'label' => 'flinkiso_catalog.field_labels.data_type'],
        ['name' => 'required_rule', 'type' => 'select', 'options' => 'required_rules', 'label' => 'flinkiso_catalog.field_labels.required_rule'],
        ['name' => 'required_condition', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.required_condition'],
        ['name' => 'lookup_key', 'type' => 'select', 'options' => 'lookups', 'label' => 'flinkiso_catalog.field_labels.lookup_key'],
        ['name' => 'relation_target', 'type' => 'select', 'options' => 'relation_targets', 'label' => 'flinkiso_catalog.field_labels.relation_target'],
        ['name' => 'rtl_rendering', 'type' => 'checkbox', 'label' => 'flinkiso_catalog.field_labels.rtl_rendering'],
        ['name' => 'status', 'type' => 'select', 'options' => 'field_status', 'label' => 'flinkiso_catalog.field_labels.status'],
        ['name' => 'validation_parameters', 'type' => 'json', 'label' => 'flinkiso_catalog.field_labels.validation_parameters'],
        ['name' => 'locale_coverage', 'type' => 'multiselect', 'options' => 'locales', 'label' => 'flinkiso_catalog.field_labels.locale_coverage'],
        ['name' => 'clause_ids', 'type' => 'multiselect', 'options' => 'clauses', 'label' => 'flinkiso_catalog.field_labels.clause_ids'],
        ['name' => 'edition_ids', 'type' => 'multiselect', 'options' => 'editions', 'label' => 'flinkiso_catalog.field_labels.edition_ids'],
        ['name' => 'validation_rule_ids', 'type' => 'multiselect', 'options' => 'validation_rules', 'label' => 'flinkiso_catalog.field_labels.validation_rule_ids'],
        ['name' => 'reusable_scope', 'type' => 'select', 'options' => 'reusable_scopes', 'label' => 'flinkiso_catalog.field_labels.reusable_scope'],
        ['name' => 'module_key', 'type' => 'text', 'label' => 'flinkiso_catalog.field_labels.module_key'],
        ['name' => 'standard_code', 'type' => 'select', 'options' => 'standard_codes', 'label' => 'flinkiso_catalog.field_labels.standard_code'],
        ['name' => 'display_order', 'type' => 'number', 'label' => 'flinkiso_catalog.field_labels.display_order'],
    ];
    protected array $columns = ['technical_key', 'label_key', 'module_key', 'data_type', 'required_rule', 'status'];

    public function store(StoreFieldRequest $request)
    {
        $data = $request->validated();
        foreach (['clause_ids', 'edition_ids', 'validation_rule_ids'] as $relation) $data[$relation] = $request->input($relation, []);
        return $this->storeEntity($request, $data);
    }

    public function update(UpdateFieldRequest $request, int $id)
    {
        $data = $request->validated();
        foreach (['clause_ids', 'edition_ids', 'validation_rule_ids'] as $relation) $data[$relation] = $request->input($relation, []);
        return $this->updateEntity($request, $id, $data);
    }

    public function dependencies(int $field)
    {
        $this->authorize('admin_iso_catalog_list');
        $record = IsoCatalogField::with('dependencies')->findOrFail($field);
        if (request()->expectsJson()) return response()->json($record->dependencies);
        $fields = IsoCatalogField::where('id', '!=', $field)->orderBy('technical_key')->get();
        return view('flinkiso.admin.catalog.fields.dependencies', compact('record', 'fields'));
    }

    public function storeDependency(StoreFieldDependencyRequest $request, int $field)
    {
        $this->authorize('admin_iso_catalog_manage');
        $data = $request->validated();
        if ((int)$data['depends_on_field_id'] === $field) return back()->withErrors(['depends_on_field_id' => __('flinkiso_catalog.dependency_cannot_self_reference')]);
        $record = IsoCatalogField::findOrFail($field);
        DB::table('iso_catalog_field_dependencies')->updateOrInsert(
            ['field_id' => $field, 'depends_on_field_id' => $data['depends_on_field_id'], 'dependency_type' => $data['dependency_type']],
            ['expression' => $data['expression'], 'parameters' => isset($data['parameters']) ? json_encode($data['parameters']) : null, 'updated_at' => now(), 'created_at' => now()]
        );
        return $request->expectsJson() ? response()->json(['message' => __('flinkiso_catalog.created')], 201) : back()->with('success', __('flinkiso_catalog.created'));
    }

    public function destroyDependency(int $field, int $dependency)
    {
        $this->authorize('admin_iso_catalog_manage');
        DB::table('iso_catalog_field_dependencies')->where('field_id', $field)->where('id', $dependency)->delete();
        return request()->expectsJson() ? response()->json([], 204) : back()->with('success', __('flinkiso_catalog.deleted'));
    }
}

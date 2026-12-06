<?php

namespace App\Http\Controllers\FlinkISO\Admin\Catalog;

use App\Http\Controllers\Controller;
use App\Repositories\FlinkISO\CatalogRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

abstract class CatalogResourceController extends Controller
{
    protected string $entity;
    protected string $viewKey;
    protected string $titleKey;
    protected string $routeKey;
    protected string $identity;
    protected array $fields = [];
    protected array $columns = [];

    public function __construct(protected CatalogRepository $catalog) {}

    public function index(Request $request)
    {
        $this->authorize('admin_iso_catalog_list');
        $filters = $this->parentFilters($request);
        $filters = array_merge($filters, $request->only(['status', 'is_active', 'module_key', 'standard_code']));
        if ($this->entity === 'clauses' && $request->filled('status')) $filters['structure_verified_status'] = $request->input('status');
        $rows = $this->catalog->paginateEntity($this->entity, $request->query('q'), $filters, (int)$request->query('per_page', 25));
        if ($request->expectsJson()) return response()->json($rows);
        return view('flinkiso.admin.catalog.'.$this->viewKey.'.index', ['rows' => $rows, 'definition' => $this->definition(), 'search' => $request->query('q')]);
    }

    public function create(Request $request)
    {
        $this->authorize('admin_iso_catalog_manage');
        $defaults = array_merge($this->creationDefaults(), $this->parentFilters($request));
        if ($request->expectsJson()) return response()->json(['definition' => $this->definition(), 'defaults' => $defaults]);
        return view('flinkiso.admin.catalog.'.$this->viewKey.'.create', ['record' => null, 'definition' => $this->definition(), 'options' => $this->catalog->formOptions(), 'defaults' => $defaults]);
    }

    public function show(int $id)
    {
        $this->authorize('admin_iso_catalog_list');
        $record = $this->catalog->findEntity($this->entity, $id);
        if (request()->expectsJson()) return response()->json($record);
        $data = ['record' => $record, 'definition' => $this->definition()];
        if ($this->entity === 'standards') $data['confirmers'] = \App\User::whereIn('role_id', \App\Models\Role::where('name', 'admin')->select('id'))->where('id', '!=', request()->user()->getAuthIdentifier())->orderBy('name')->get();
        return view('flinkiso.admin.catalog.'.$this->viewKey.'.show', $data);
    }

    public function edit(int $id)
    {
        $this->authorize('admin_iso_catalog_manage');
        $record = $this->catalog->findEntity($this->entity, $id);
        if (request()->expectsJson()) return response()->json(['data' => $record, 'definition' => $this->definition()]);
        return view('flinkiso.admin.catalog.'.$this->viewKey.'.edit', ['record' => $record, 'definition' => $this->definition(), 'options' => $this->catalog->formOptions(), 'defaults' => []]);
    }

    protected function storeEntity(\App\Http\Requests\FlinkISO\Admin\Catalog\CatalogAdminRequest $request, ?array $validated = null)
    {
        $record = $this->catalog->createEntity($this->entity, $validated ?? $request->validated());
        if ($request->expectsJson()) return response()->json(['data' => $record], 201);
        return redirect()->route($this->routeKey . '.show', $record->id)->with('success', __('flinkiso_catalog.created'));
    }

    protected function updateEntity(\App\Http\Requests\FlinkISO\Admin\Catalog\CatalogAdminRequest $request, int $id, ?array $validated = null)
    {
        $record = $this->catalog->updateEntity($this->entity, $id, $validated ?? $request->validated());
        if ($request->expectsJson()) return response()->json(['data' => $record]);
        return redirect()->route($this->routeKey . '.show', $record->id)->with('success', __('flinkiso_catalog.updated'));
    }

    public function destroy(int $id)
    {
        $this->authorize('admin_iso_catalog_manage');
        try { $this->catalog->deleteEntity($this->entity, $id); }
        catch (\Illuminate\Validation\ValidationException $e) {
            if (request()->expectsJson()) return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
            return back()->withErrors($e->errors());
        }
        if (request()->expectsJson()) return response()->json([], 204);
        return redirect()->route($this->routeKey . '.index')->with('success', __('flinkiso_catalog.deleted'));
    }

    protected function parentFilters(Request $request): array
    {
        $mapping = ['standard' => 'standard_id', 'edition' => 'edition_id', 'module' => 'module_id', 'lookup' => 'lookup_id'];
        $filters = [];
        foreach ($mapping as $route => $column) {
            $value = $request->route($route) ?? $request->query($route);
            if ($value !== null) $filters[$column] = is_object($value) ? $value->getKey() : (int)$value;
        }
        return $filters;
    }

    protected function creationDefaults(): array
    {
        return match ($this->entity) {
            'standards' => ['is_active' => true], 'modules' => ['is_active' => true, 'name' => '{"en":""}'],
            'lookups' => ['is_active' => true, 'version' => 1, 'label_key' => '{"en":""}'],
            'editions' => ['status' => 'active'], 'clauses' => ['structure_verified_status' => 'unverified'],
            'fields' => ['data_type' => 'string', 'required_rule' => 'optional', 'reusable_scope' => 'module', 'status' => 'proposed', 'validation_parameters' => '{}'],
            'field-groups' => ['name' => '{"en":""}'],
            'validation-rules' => ['status' => 'active', 'parameters' => '{}'],
            default => [],
        };
    }

    protected function definition(): array
    {
        $options = $this->catalog->formOptions();
        $options['required_rules'] = ['always' => __('flinkiso_catalog.always'), 'conditional' => __('flinkiso_catalog.conditional'), 'optional' => __('flinkiso_catalog.optional')];
        $options['field_status'] = ['proposed' => __('flinkiso_catalog.proposed'), 'active' => __('flinkiso_catalog.active'), 'inactive' => __('flinkiso_catalog.inactive'), 'retired' => __('flinkiso_catalog.retired')];
        $options['rule_status'] = ['active' => __('flinkiso_catalog.active'), 'inactive' => __('flinkiso_catalog.inactive'), 'retired' => __('flinkiso_catalog.retired')];
        $options['edition_status'] = ['active' => __('flinkiso_catalog.active'), 'inactive' => __('flinkiso_catalog.inactive'), 'proposed' => __('flinkiso_catalog.proposed'), 'retired' => __('flinkiso_catalog.retired')];
        $options['verification_status'] = ['unverified' => __('flinkiso_catalog.unverified'), 'verified' => __('flinkiso_catalog.verified'), 'not_applicable' => __('flinkiso_catalog.not_applicable')];
        $types = ['string' => __('flinkiso_catalog.types.string'), 'string:20' => __('flinkiso_catalog.types.string_length', ['length' => 20]), 'string:50' => __('flinkiso_catalog.types.string_length', ['length' => 50]), 'string:100' => __('flinkiso_catalog.types.string_length', ['length' => 100]), 'string:255' => __('flinkiso_catalog.types.string_length', ['length' => 255]), 'text' => __('flinkiso_catalog.types.text'), 'integer' => __('flinkiso_catalog.types.integer'), 'decimal' => __('flinkiso_catalog.types.decimal'), 'date' => __('flinkiso_catalog.types.date'), 'datetime' => __('flinkiso_catalog.types.datetime'), 'boolean' => __('flinkiso_catalog.types.boolean'), 'enum' => __('flinkiso_catalog.types.enum'), 'relation' => __('flinkiso_catalog.types.relation'), 'json' => __('flinkiso_catalog.types.json'), 'attachment' => __('flinkiso_catalog.types.attachment')];
        $options['data_types'] = $types;
        $options['reusable_scopes'] = ['common' => __('flinkiso_catalog.scopes.common'), 'standard' => __('flinkiso_catalog.scopes.standard'), 'module' => __('flinkiso_catalog.scopes.module')];
        $options['locales'] = ['en' => __('flinkiso_catalog.locales.en'), 'ar' => __('flinkiso_catalog.locales.ar'), 'el' => __('flinkiso_catalog.locales.el'), 'ur' => __('flinkiso_catalog.locales.ur')];
        $options['relation_targets'] = ['users' => __('flinkiso_catalog.users'), 'departments' => __('flinkiso_catalog.departments'), 'processes' => __('flinkiso_catalog.processes')];
        $options['standard_codes'] = $options['standards']->pluck('code', 'code')->all();
        $options['standards'] = $options['standards']->pluck('code', 'id')->all();
        $options['editions'] = $options['editions']->mapWithKeys(fn($x) => [$x->id => ($x->standard?->code ?? '') . ' / ' . $x->version_year])->all();
        $options['clauses'] = $options['clauses']->mapWithKeys(fn($x) => [$x->id => ($x->edition?->version_year ?? '') . ' / ' . $x->clause_number])->all();
        $options['modules'] = $options['modules']->pluck('technical_key', 'id')->all();
        $options['field_groups'] = $options['field_groups']->pluck('technical_key', 'id')->all();
        $options['validation_rules'] = $options['validation_rules']->pluck('rule_id', 'id')->all();
        $options['lookups'] = $options['lookups']->pluck('technical_key', 'technical_key')->all();
        return ['entity' => $this->entity, 'view_key' => $this->viewKey, 'title' => __($this->titleKey), 'route' => $this->routeKey,
            'identity' => $this->identity, 'fields' => $this->fields, 'columns' => $this->columns, 'options' => $options];
    }
}

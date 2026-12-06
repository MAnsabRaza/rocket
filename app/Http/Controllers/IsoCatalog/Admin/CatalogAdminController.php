<?php

namespace App\Http\Controllers\IsoCatalog\Admin;

use App\Http\Controllers\Controller;
use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shared, permission-aware CRUD surface for M12.8 catalog administration.
 *
 * Every action authorizes a Laravel Gate (never a role name). Concrete
 * controllers only declare their model, views, columns, fields and rules.
 */
abstract class CatalogAdminController extends Controller
{
    protected string $entity;
    protected string $modelClass;
    protected string $routeName;
    protected string $singular;
    protected string $titleKey;
    protected array $columns = [];
    protected array $fields = [];
    protected array $searchable = [];
    protected array $filterable = [];
    protected array $showRelations = [];
    protected string $orderColumn = 'id';
    protected string $orderDirection = 'asc';
    protected int $catalogPerPage = 25;
    /** @var array<int, string> Request keys rendered as JSON textareas in the Blade form. */
    protected array $jsonFields = [];

    public function index(Request $request)
    {
        $this->authorize('admin_iso_catalog_list');

        $query = $this->modelClass::query();
        $search = trim((string) $request->query('q', ''));
        if ($search !== '' && $this->searchable) {
            $query->where(function ($q) use ($search) {
                foreach ($this->searchable as $index => $column) {
                    $index === 0
                        ? $q->where($column, 'like', '%' . $search . '%')
                        : $q->orWhere($column, 'like', '%' . $search . '%');
                }
            });
        }
        foreach ($this->filterable as $column) {
            if ($request->filled($column)) $query->where($column, $request->query($column));
        }

        $rows = $query->orderBy($this->orderColumn, $this->orderDirection)
            ->paginate(min(max((int) $request->query('per_page', $this->catalogPerPage), 1), 100))
            ->withQueryString();

        if ($request->expectsJson()) return response()->json($rows);

        return view("iso-catalog.admin.{$this->entity}.index", [
            'definition' => $this->definition(),
            'rows' => $rows,
            'search' => $search,
        ]);
    }

    public function create(Request $request)
    {
        $this->authorize('admin_iso_catalog_manage');

        if ($request->expectsJson()) {
            return response()->json(['definition' => $this->definition(), 'defaults' => $this->defaults()]);
        }

        return view("iso-catalog.admin.{$this->entity}.create", [
            'definition' => $this->definition(),
            'record' => null,
            'defaults' => $this->defaults(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('admin_iso_catalog_manage');
        $this->normalizeJsonInput($request);
        $data = $request->validate($this->rules(null));
        $data = $this->prepareData($data, null);

        $record = DB::transaction(function () use ($data, $request) {
            /** @var Model $record */
            $record = $this->modelClass::create($data);
            $this->afterSave($record, $request->all(), true);
            return $record->fresh();
        });

        if ($request->expectsJson()) return response()->json(['data' => $record], 201);

        return redirect()->route($this->routeName . '.show', $record->getKey())
            ->with('success', __('flinkiso_catalog.created'));
    }

    public function show(Request $request, int $id)
    {
        $this->authorize('admin_iso_catalog_list');
        $record = $this->modelClass::with($this->showRelations)->findOrFail($id);

        if ($request->expectsJson()) return response()->json(['data' => $record]);

        return view("iso-catalog.admin.{$this->entity}.show", [
            'definition' => $this->definition(),
            'record' => $record,
        ]);
    }

    public function edit(Request $request, int $id)
    {
        $this->authorize('admin_iso_catalog_manage');
        $record = $this->modelClass::with($this->showRelations)->findOrFail($id);

        if ($request->expectsJson()) {
            return response()->json(['definition' => $this->definition(), 'data' => $record, 'defaults' => []]);
        }

        return view("iso-catalog.admin.{$this->entity}.edit", [
            'definition' => $this->definition(),
            'record' => $record,
            'defaults' => [],
        ]);
    }

    public function update(Request $request, int $id)
    {
        $this->authorize('admin_iso_catalog_manage');
        $record = $this->modelClass::findOrFail($id);
        $this->normalizeJsonInput($request);
        $data = $request->validate($this->rules($record));
        $data = $this->prepareData($data, $record);

        DB::transaction(function () use ($record, $data, $request) {
            $record->fill($data)->save();
            $this->afterSave($record, $request->all(), false);
        });
        $record = $record->fresh();

        if ($request->expectsJson()) return response()->json(['data' => $record]);

        return redirect()->route($this->routeName . '.show', $record->getKey())
            ->with('success', __('flinkiso_catalog.updated'));
    }

    public function destroy(Request $request, int $id)
    {
        $this->authorize('admin_iso_catalog_manage');
        $record = $this->modelClass::findOrFail($id);

        try {
            $this->deleteRecord($record);
        } catch (\DomainException | ValidationException $e) {
            if ($request->expectsJson()) {
                $errors = $e instanceof ValidationException ? $e->errors() : ['catalog' => [$e->getMessage()]];
                return response()->json(['message' => $e->getMessage(), 'errors' => $errors], 422);
            }
            return back()->withErrors($e instanceof ValidationException ? $e->errors() : ['catalog' => $e->getMessage()]);
        }

        if ($request->expectsJson()) return response()->json(['deleted' => true], 200);

        return redirect()->route($this->routeName . '.index')->with('success', __('flinkiso_catalog.deleted'));
    }

    protected function deleteRecord(Model $record): void
    {
        $record->delete();
    }

    /** @return array<string, mixed> */
    protected function rules(?Model $record): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    protected function defaults(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    protected function prepareData(array $data, ?Model $record): array
    {
        return $data;
    }

    /** Decode JSON textarea input before validation so array rules apply to both forms and APIs. */
    protected function normalizeJsonInput(Request $request): void
    {
        foreach ($this->jsonFields as $field) {
            $value = $request->input($field);
            if (!is_string($value)) continue;
            if (trim($value) === '') {
                $request->merge([$field => null]);
                continue;
            }
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) $request->merge([$field => $decoded]);
        }
    }

    protected function afterSave(Model $record, array $requestData, bool $created): void
    {
    }

    /** @return array<string, mixed> */
    protected function definition(): array
    {
        return [
            'entity' => $this->entity,
            'title' => __($this->titleKey),
            'route' => $this->routeName,
            'singular' => $this->singular,
            'columns' => $this->columns,
            'fields' => $this->fields,
            'options' => $this->options(),
        ];
    }

    /** @return array<string, mixed> */
    protected function options(): array
    {
        return [
            'standards' => IsoCatalogStandard::orderBy('code')->pluck('code', 'id')->all(),
            'standard_codes' => IsoCatalogStandard::orderBy('code')->pluck('code', 'code')->all(),
            'editions' => IsoCatalogEdition::with('standard')->orderBy('version_year')->get()
                ->mapWithKeys(fn ($e) => [$e->id => ($e->standard?->code ?? '') . ' / ' . $e->version_year])->all(),
            'clauses' => IsoCatalogClause::with('edition.standard')->orderBy('clause_number')->get()
                ->mapWithKeys(fn ($c) => [$c->id => ($c->edition?->standard?->code ?? '') . ' / ' . ($c->edition?->version_year ?? '') . ' / ' . $c->clause_number])->all(),
            'modules' => IsoCatalogModule::orderBy('technical_key')->pluck('technical_key', 'id')->all(),
            'field_groups' => IsoCatalogFieldGroup::orderBy('technical_key')->pluck('technical_key', 'id')->all(),
            'lookups' => IsoCatalogLookup::orderBy('technical_key')->pluck('technical_key', 'technical_key')->all(),
            'validation_rules' => IsoCatalogValidationRule::orderBy('rule_id')->pluck('rule_id', 'id')->all(),
            'fields' => IsoCatalogField::orderBy('technical_key')->pluck('technical_key', 'id')->all(),
            'users' => \App\User::orderBy('full_name')->get()->mapWithKeys(fn ($u) => [$u->id => trim(($u->full_name ?: $u->email) . ' #' . $u->id)])->all(),
            'data_types' => ['string', 'string:20', 'string:50', 'string:100', 'string:255', 'text', 'integer', 'decimal', 'date', 'datetime', 'boolean', 'enum', 'relation', 'attachment', 'json'],
            'required_rules' => ['always', 'conditional', 'optional'],
            'reusable_scopes' => ['common', 'standard', 'module'],
            'field_statuses' => ['proposed', 'active', 'inactive', 'retired'],
            'edition_statuses' => ['active', 'inactive', 'proposed', 'retired'],
            'rule_statuses' => ['active', 'inactive', 'retired'],
            'verification_statuses' => ['unverified', 'verified', 'not_applicable'],
            'relation_targets' => ['users', 'departments', 'processes'],
            'write_policies' => ['ordinary', 'workflow_only', 'system_only'],
            'import_api_rules' => ['validate_as_user_input', 'reject', 'ignore'],
            'locales' => ['en', 'el', 'ar', 'ur'],
            'dependency_actions' => ['show', 'hide', 'require', 'optional', 'enable', 'disable'],
            'dependency_types' => ['required_when', 'visible_when', 'enabled_when'],
            'version_statuses' => ['draft', 'returned', 'published', 'retired'],
        ];
    }

    /** @return array<string, mixed> */
    protected function fieldOptions(): array
    {
        return $this->options();
    }

    protected function label(string $key): string
    {
        return __('flinkiso_catalog.field_labels.' . $key);
    }
}

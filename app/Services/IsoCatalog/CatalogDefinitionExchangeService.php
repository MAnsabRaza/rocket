<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogDependency;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogValidationRule;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M12.8 whole-catalog definition exchange.
 *
 * This is deliberately separate from the M12.5 `CatalogImportExportService`
 * (record import/export plus per-table CSV export). The M12.8 requirement asks
 * for a JSON definition bundle with reference validation and transactional
 * import. Overwriting the M12.5 service would break signed-off behaviour.
 *
 * Export uses natural keys (standard code, technical keys, rule IDs) so a
 * bundle can move between databases without depending on auto-increment IDs.
 */
class CatalogDefinitionExchangeService
{
    public const FORMAT = 'flinkiso-catalog-definitions';
    public const SCHEMA_VERSION = '1.0';

    /** @var array<string, int> */
    private array $standardIds = [];
    /** @var array<string, int> */
    private array $editionIds = [];
    /** @var array<string, int> */
    private array $clauseIds = [];
    /** @var array<string, int> */
    private array $moduleIds = [];
    /** @var array<string, int> */
    private array $fieldGroupIds = [];
    /** @var array<string, int> */
    private array $fieldIds = [];
    /** @var array<string, int> */
    private array $lookupIds = [];
    /** @var array<string, int> */
    private array $ruleIds = [];

    public function export(): array
    {
        Gate::authorize('admin_iso_catalog_import_export');

        return [
            'format' => self::FORMAT,
            'schema_version' => self::SCHEMA_VERSION,
            'exported_at' => now()->toIso8601String(),
            'standards' => IsoCatalogStandard::orderBy('code')->get()->map(fn ($s) => [
                'code' => $s->code, 'title' => $s->title, 'is_active' => (bool) $s->is_active,
            ])->all(),
            'editions' => IsoCatalogEdition::with('standard')->orderBy('standard_id')->orderBy('version_year')->get()->map(fn ($e) => [
                'standard_code' => $e->standard?->code,
                'version_year' => (int) $e->version_year,
                'published_date' => $e->published_date?->format('Y-m-d'),
                'status' => $e->status,
            ])->all(),
            'clauses' => IsoCatalogClause::with('edition.standard')->orderBy('edition_id')->orderBy('clause_number')->get()->map(fn ($c) => [
                'standard_code' => $c->edition?->standard?->code,
                'version_year' => (int) ($c->edition?->version_year ?? 0),
                'clause_number' => $c->clause_number,
                'title' => $c->title,
                'structure_verified_status' => $c->structure_verified_status,
            ])->all(),
            'modules' => IsoCatalogModule::orderBy('technical_key')->get()->map(fn ($m) => [
                'technical_key' => $m->technical_key, 'name' => $m->name, 'description' => $m->description, 'is_active' => (bool) $m->is_active,
            ])->all(),
            'field_groups' => IsoCatalogFieldGroup::with('module')->orderBy('technical_key')->get()->map(fn ($g) => [
                'technical_key' => $g->technical_key,
                'module_key' => $g->module?->technical_key,
                'name' => $g->name,
                'display_order' => (int) $g->display_order,
            ])->all(),
            'fields' => IsoCatalogField::with(['fieldGroup', 'clauses.edition.standard', 'editions.standard', 'validationRules'])
                ->orderBy('technical_key')->get()->map(fn ($f) => $this->exportField($f))->all(),
            'lookups' => IsoCatalogLookup::with('values')->orderBy('technical_key')->get()->map(fn ($l) => [
                'technical_key' => $l->technical_key,
                'label_key' => $l->label_key,
                'version' => (int) $l->version,
                'is_active' => (bool) $l->is_active,
                'values' => $l->values->map(fn ($v) => [
                    'value_key' => $v->value_key,
                    'label_key' => $v->label_key,
                    'sort_order' => (int) $v->sort_order,
                    'is_active' => (bool) $v->is_active,
                ])->all(),
            ])->all(),
            'validation_rules' => IsoCatalogValidationRule::orderBy('rule_id')->get()->map(fn ($r) => [
                'rule_id' => $r->rule_id,
                'rule_type' => $r->rule_type,
                'description' => $r->description,
                'default_message_key' => $r->default_message_key,
                'parameters' => $r->parameters,
                'status' => $r->status,
            ])->all(),
            'dependencies' => IsoCatalogDependency::with(['sourceField', 'targetField'])->orderBy('dependency_key')->get()->map(fn ($d) => [
                'dependency_key' => $d->dependency_key,
                'source_field_key' => $d->sourceField?->technical_key,
                'target_field_key' => $d->targetField?->technical_key,
                'condition_expression' => $d->condition_expression,
                'action' => $d->action,
                'parameters' => $d->parameters,
                'status' => $d->status,
            ])->all(),
            'field_dependencies' => DB::table('iso_catalog_field_dependencies as d')
                ->join('iso_catalog_fields as f', 'f.id', '=', 'd.field_id')
                ->join('iso_catalog_fields as p', 'p.id', '=', 'd.depends_on_field_id')
                ->orderBy('f.technical_key')->orderBy('p.technical_key')
                ->get(['f.technical_key as field_key', 'p.technical_key as depends_on_field_key', 'd.dependency_type', 'd.expression', 'd.parameters'])
                ->map(fn ($row) => [
                    'field_key' => $row->field_key,
                    'depends_on_field_key' => $row->depends_on_field_key,
                    'dependency_type' => $row->dependency_type,
                    'expression' => $row->expression,
                    'parameters' => is_string($row->parameters) ? json_decode($row->parameters, true) : $row->parameters,
                ])->all(),
        ];
    }

    /** @return array<string, int> */
    public function import(string $jsonContent, User $actor): array
    {
        Gate::forUser($actor)->authorize('admin_iso_catalog_import_export');

        $payload = json_decode($jsonContent, true);
        if (!is_array($payload)) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.errors.invalid_json')]);
        }
        if (isset($payload['format']) && $payload['format'] !== self::FORMAT) {
            throw ValidationException::withMessages(['catalog' => __('flinkiso_catalog.errors.invalid_format')]);
        }

        $errors = [];
        $this->indexExisting($errors);

        return DB::transaction(function () use ($payload, $actor, &$errors) {
            $counts = [
                'standards' => 0, 'editions' => 0, 'clauses' => 0, 'modules' => 0,
                'field_groups' => 0, 'fields' => 0, 'lookups' => 0, 'lookup_values' => 0,
                'validation_rules' => 0, 'dependencies' => 0, 'field_dependencies' => 0,
            ];

            $this->importStandards($payload['standards'] ?? [], $errors, $counts);
            $this->importEditions($payload['editions'] ?? [], $errors, $counts);
            $this->importClauses($payload['clauses'] ?? [], $errors, $counts);
            $this->importModules($payload['modules'] ?? [], $errors, $counts);
            $this->importFieldGroups($payload['field_groups'] ?? [], $errors, $counts);
            $this->importLookups($payload['lookups'] ?? [], $errors, $counts);
            $this->importValidationRules($payload['validation_rules'] ?? [], $errors, $counts);
            $this->importFields($payload['fields'] ?? [], $errors, $counts);
            $this->importDependencies($payload['dependencies'] ?? [], $errors, $counts);
            $this->importFieldDependencies($payload['field_dependencies'] ?? [], $errors, $counts);

            if ($errors) {
                // Throwing inside the transaction rolls the whole import back.
                throw ValidationException::withMessages(['catalog' => array_values(array_unique($errors))]);
            }

            $counts['total'] = array_sum($counts);

            return $counts;
        });
    }

    private function exportField(IsoCatalogField $f): array
    {
        return [
            'technical_key' => $f->technical_key,
            'label_key' => $f->label_key,
            'label_en' => $f->label_en,
            'field_group_key' => $f->fieldGroup?->technical_key,
            'data_type' => $f->data_type,
            'required_rule' => $f->required_rule,
            'required_condition' => $f->required_condition,
            'validation_parameters' => $f->validation_parameters,
            'reusable_scope' => $f->reusable_scope,
            'locale_coverage' => $f->locale_coverage,
            'rtl_rendering' => (bool) $f->rtl_rendering,
            'status' => $f->status,
            'module_key' => $f->module_key,
            'standard_code' => $f->standard_code,
            'edition_applicability' => $f->edition_applicability,
            'lookup_key' => $f->lookup_key,
            'relation_target' => $f->relation_target,
            'legacy_key' => $f->legacy_key,
            'clause_verification' => $f->clause_verification,
            'verification_level' => $f->verification_level,
            'permission_family' => $f->permission_family,
            'edit_permission' => $f->edit_permission,
            'record_scope_rule' => $f->record_scope_rule,
            'report_usage' => $f->report_usage,
            'greek_key' => $f->greek_key,
            'help_key' => $f->help_key,
            'help_source_en' => $f->help_source_en,
            'greek_coverage' => $f->greek_coverage,
            'notes' => $f->notes,
            'display_order' => (int) $f->display_order,
            'default_value' => $f->default_value,
            'editable' => (bool) $f->editable,
            'visibility_rule' => $f->visibility_rule,
            'lookup_source' => $f->lookup_source,
            'reporting_meta' => $f->reporting_meta,
            'import_export_key' => $f->import_export_key,
            'version' => (int) $f->version,
            'audit_required' => (bool) $f->audit_required,
            'write_policy' => $f->write_policy,
            'import_api_rule' => $f->import_api_rule,
            'clauses' => $f->clauses->map(fn ($c) => [
                'standard_code' => $c->edition?->standard?->code,
                'version_year' => (int) ($c->edition?->version_year ?? 0),
                'clause_number' => $c->clause_number,
            ])->all(),
            'editions' => $f->editions->map(fn ($e) => [
                'standard_code' => $e->standard?->code,
                'version_year' => (int) $e->version_year,
            ])->all(),
            'validation_rule_ids' => $f->validationRules->pluck('rule_id')->all(),
        ];
    }

    private function indexExisting(array &$errors): void
    {
        foreach (IsoCatalogStandard::all() as $s) $this->standardIds[$s->code] = (int) $s->id;
        foreach (IsoCatalogEdition::with('standard')->get() as $e) $this->editionIds[$this->editionKey($e->standard?->code, (int) $e->version_year)] = (int) $e->id;
        foreach (IsoCatalogClause::with('edition.standard')->get() as $c) $this->clauseIds[$this->clauseKey($c->edition?->standard?->code, (int) ($c->edition?->version_year ?? 0), $c->clause_number)] = (int) $c->id;
        foreach (IsoCatalogModule::all() as $m) $this->moduleIds[$m->technical_key] = (int) $m->id;
        foreach (IsoCatalogFieldGroup::all() as $g) $this->fieldGroupIds[$g->technical_key] = (int) $g->id;
        foreach (IsoCatalogField::all() as $f) $this->fieldIds[$f->technical_key] = (int) $f->id;
        foreach (IsoCatalogLookup::all() as $l) $this->lookupIds[$l->technical_key] = (int) $l->id;
        foreach (IsoCatalogValidationRule::all() as $r) $this->ruleIds[$r->rule_id] = (int) $r->id;
    }

    private function importStandards(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "standards[$i] must be an object."; continue; }
            $code = trim((string) ($row['code'] ?? ''));
            if ($code === '') { $errors[] = "standards[$i].code is required."; continue; }
            if (isset($this->standardIds[$code])) { $errors[] = "Duplicate standard code: $code."; continue; }
            $standard = IsoCatalogStandard::create([
                'code' => $code,
                'title' => (string) ($row['title'] ?? $code),
                'is_active' => (bool) ($row['is_active'] ?? true),
            ]);
            $this->standardIds[$code] = (int) $standard->id;
            $counts['standards']++;
        }
    }

    private function importEditions(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "editions[$i] must be an object."; continue; }
            $code = trim((string) ($row['standard_code'] ?? ''));
            $year = (int) ($row['version_year'] ?? 0);
            if (!isset($this->standardIds[$code])) { $errors[] = "editions[$i] references unknown standard: $code."; continue; }
            if ($year < 1900 || $year > 2200) { $errors[] = "editions[$i].version_year is invalid."; continue; }
            $key = $this->editionKey($code, $year);
            if (isset($this->editionIds[$key])) { $errors[] = "Duplicate edition $code/$year."; continue; }
            $edition = IsoCatalogEdition::create([
                'standard_id' => $this->standardIds[$code],
                'version_year' => $year,
                'published_date' => $row['published_date'] ?? null,
                'status' => (string) ($row['status'] ?? 'active'),
            ]);
            $this->editionIds[$key] = (int) $edition->id;
            $counts['editions']++;
        }
    }

    private function importClauses(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "clauses[$i] must be an object."; continue; }
            $code = trim((string) ($row['standard_code'] ?? ''));
            $year = (int) ($row['version_year'] ?? 0);
            $number = trim((string) ($row['clause_number'] ?? ''));
            if ($number === '') { $errors[] = "clauses[$i].clause_number is required."; continue; }
            $editionId = $this->editionIds[$this->editionKey($code, $year)] ?? null;
            if (!$editionId) { $errors[] = "clauses[$i] references unknown edition $code/$year."; continue; }
            $key = $this->clauseKey($code, $year, $number);
            if (isset($this->clauseIds[$key])) { $errors[] = "Duplicate clause $code/$year/$number."; continue; }
            $clause = IsoCatalogClause::create([
                'edition_id' => $editionId,
                'clause_number' => $number,
                'title' => $row['title'] ?? null,
                'structure_verified_status' => (string) ($row['structure_verified_status'] ?? 'unverified'),
            ]);
            $this->clauseIds[$key] = (int) $clause->id;
            $counts['clauses']++;
        }
    }

    private function importModules(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "modules[$i] must be an object."; continue; }
            $key = trim((string) ($row['technical_key'] ?? ''));
            if ($key === '') { $errors[] = "modules[$i].technical_key is required."; continue; }
            if (isset($this->moduleIds[$key])) { $errors[] = "Duplicate module: $key."; continue; }
            $module = IsoCatalogModule::create([
                'technical_key' => $key,
                'name' => $row['name'] ?? ['en' => $key],
                'description' => $row['description'] ?? null,
                'is_active' => (bool) ($row['is_active'] ?? true),
            ]);
            $this->moduleIds[$key] = (int) $module->id;
            $counts['modules']++;
        }
    }

    private function importFieldGroups(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "field_groups[$i] must be an object."; continue; }
            $key = trim((string) ($row['technical_key'] ?? ''));
            if ($key === '') { $errors[] = "field_groups[$i].technical_key is required."; continue; }
            if (isset($this->fieldGroupIds[$key])) { $errors[] = "Duplicate field group: $key."; continue; }
            $moduleKey = $row['module_key'] ?? null;
            if ($moduleKey !== null && $moduleKey !== '' && !isset($this->moduleIds[$moduleKey])) {
                $errors[] = "field_groups[$i] references unknown module: $moduleKey."; continue;
            }
            $group = IsoCatalogFieldGroup::create([
                'technical_key' => $key,
                'module_id' => $moduleKey ? $this->moduleIds[$moduleKey] : null,
                'name' => $row['name'] ?? ['en' => $key],
                'display_order' => (int) ($row['display_order'] ?? 0),
            ]);
            $this->fieldGroupIds[$key] = (int) $group->id;
            $counts['field_groups']++;
        }
    }

    private function importLookups(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "lookups[$i] must be an object."; continue; }
            $key = trim((string) ($row['technical_key'] ?? ''));
            if ($key === '') { $errors[] = "lookups[$i].technical_key is required."; continue; }
            if (isset($this->lookupIds[$key])) { $errors[] = "Duplicate lookup: $key."; continue; }
            $lookup = IsoCatalogLookup::create([
                'technical_key' => $key,
                'label_key' => $row['label_key'] ?? ['en' => $key],
                'version' => (int) ($row['version'] ?? 1),
                'is_active' => (bool) ($row['is_active'] ?? true),
            ]);
            $this->lookupIds[$key] = (int) $lookup->id;
            $counts['lookups']++;

            $seen = [];
            foreach ((array) ($row['values'] ?? []) as $j => $value) {
                if (!is_array($value)) { $errors[] = "lookups[$i].values[$j] must be an object."; continue; }
                $valueKey = trim((string) ($value['value_key'] ?? ''));
                if ($valueKey === '') { $errors[] = "lookups[$i].values[$j].value_key is required."; continue; }
                if (isset($seen[$valueKey])) { $errors[] = "Duplicate lookup value $key/$valueKey."; continue; }
                $seen[$valueKey] = true;
                IsoCatalogLookupValue::create([
                    'lookup_id' => $lookup->id,
                    'value_key' => $valueKey,
                    'label_key' => $value['label_key'] ?? ['en' => $valueKey],
                    'sort_order' => (int) ($value['sort_order'] ?? 0),
                    'is_active' => (bool) ($value['is_active'] ?? true),
                ]);
                $counts['lookup_values']++;
            }
        }
    }

    private function importValidationRules(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "validation_rules[$i] must be an object."; continue; }
            $ruleId = trim((string) ($row['rule_id'] ?? ''));
            if ($ruleId === '') { $errors[] = "validation_rules[$i].rule_id is required."; continue; }
            if (isset($this->ruleIds[$ruleId])) { $errors[] = "Duplicate validation rule: $ruleId."; continue; }
            $rule = IsoCatalogValidationRule::create([
                'rule_id' => $ruleId,
                'rule_type' => (string) ($row['rule_type'] ?? 'custom'),
                'description' => $row['description'] ?? null,
                'default_message_key' => $row['default_message_key'] ?? null,
                'parameters' => $row['parameters'] ?? null,
                'status' => (string) ($row['status'] ?? 'active'),
            ]);
            $this->ruleIds[$ruleId] = (int) $rule->id;
            $counts['validation_rules']++;
        }
    }

    private function importFields(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "fields[$i] must be an object."; continue; }
            $key = trim((string) ($row['technical_key'] ?? ''));
            if ($key === '') { $errors[] = "fields[$i].technical_key is required."; continue; }
            if (isset($this->fieldIds[$key])) { $errors[] = "Duplicate field: $key."; continue; }
            if (trim((string) ($row['label_key'] ?? '')) === '') { $errors[] = "fields[$i].label_key is required."; continue; }
            if (trim((string) ($row['data_type'] ?? '')) === '') { $errors[] = "fields[$i].data_type is required."; continue; }

            $groupKey = $row['field_group_key'] ?? null;
            if ($groupKey !== null && $groupKey !== '' && !isset($this->fieldGroupIds[$groupKey])) {
                $errors[] = "fields[$i] references unknown field group: $groupKey."; continue;
            }
            $lookupKey = $row['lookup_key'] ?? null;
            if ($lookupKey !== null && $lookupKey !== '' && !isset($this->lookupIds[$lookupKey])) {
                $errors[] = "fields[$i] references unknown lookup: $lookupKey."; continue;
            }
            $standardCode = $row['standard_code'] ?? null;
            if ($standardCode !== null && $standardCode !== '' && !isset($this->standardIds[$standardCode])) {
                $errors[] = "fields[$i] references unknown standard: $standardCode."; continue;
            }

            $ruleIds = [];
            foreach ((array) ($row['validation_rule_ids'] ?? []) as $ruleId) {
                if (!isset($this->ruleIds[(string) $ruleId])) { $errors[] = "fields[$i] references unknown validation rule: $ruleId."; continue 2; }
                $ruleIds[] = $this->ruleIds[(string) $ruleId];
            }

            $clauseIds = [];
            foreach ((array) ($row['clauses'] ?? []) as $ref) {
                $refKey = $this->clauseKey($ref['standard_code'] ?? '', (int) ($ref['version_year'] ?? 0), (string) ($ref['clause_number'] ?? ''));
                if (!isset($this->clauseIds[$refKey])) { $errors[] = "fields[$i] references unknown clause: " . ($ref['clause_number'] ?? '?'); continue 2; }
                $clauseIds[] = $this->clauseIds[$refKey];
            }
            $editionIds = [];
            foreach ((array) ($row['editions'] ?? []) as $ref) {
                $refKey = $this->editionKey($ref['standard_code'] ?? '', (int) ($ref['version_year'] ?? 0));
                if (!isset($this->editionIds[$refKey])) { $errors[] = "fields[$i] references unknown edition."; continue 2; }
                $editionIds[] = $this->editionIds[$refKey];
            }

            $attributes = $this->fieldAttributes($row);
            $attributes['field_group_id'] = $groupKey ? $this->fieldGroupIds[$groupKey] : null;
            $attributes['lookup_key'] = $lookupKey ?: null;
            $attributes['standard_id'] = $standardCode ? $this->standardIds[$standardCode] : null;
            $attributes['status'] = 'proposed'; // working copy; activated on publish

            $field = IsoCatalogField::create($attributes);
            $this->fieldIds[$key] = (int) $field->id;
            if ($clauseIds) $field->clauses()->sync($clauseIds);
            if ($editionIds) $field->editions()->sync($editionIds);
            if ($ruleIds) $field->validationRules()->sync($ruleIds);
            $counts['fields']++;
        }
    }

    private function importDependencies(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "dependencies[$i] must be an object."; continue; }
            $key = trim((string) ($row['dependency_key'] ?? ''));
            if ($key === '') { $errors[] = "dependencies[$i].dependency_key is required."; continue; }
            if (IsoCatalogDependency::where('dependency_key', $key)->exists()) { $errors[] = "Duplicate dependency: $key."; continue; }
            $source = trim((string) ($row['source_field_key'] ?? ''));
            if (!isset($this->fieldIds[$source])) { $errors[] = "dependencies[$i] references unknown source field: $source."; continue; }
            $targetKey = $row['target_field_key'] ?? null;
            if ($targetKey !== null && $targetKey !== '' && !isset($this->fieldIds[$targetKey])) {
                $errors[] = "dependencies[$i] references unknown target field: $targetKey."; continue;
            }
            $action = (string) ($row['action'] ?? 'require');
            if (!in_array($action, ['show', 'hide', 'require', 'optional', 'enable', 'disable'], true)) {
                $errors[] = "dependencies[$i].action is invalid."; continue;
            }
            IsoCatalogDependency::create([
                'dependency_key' => $key,
                'source_field_id' => $this->fieldIds[$source],
                'target_field_id' => $targetKey ? $this->fieldIds[$targetKey] : null,
                'condition_expression' => (string) ($row['condition_expression'] ?? ''),
                'action' => $action,
                'parameters' => $row['parameters'] ?? null,
                'status' => (string) ($row['status'] ?? 'active'),
            ]);
            $counts['dependencies']++;
        }
    }

    private function importFieldDependencies(array $rows, array &$errors, array &$counts): void
    {
        foreach ($rows as $i => $row) {
            if (!is_array($row)) { $errors[] = "field_dependencies[$i] must be an object."; continue; }
            $fieldKey = trim((string) ($row['field_key'] ?? ''));
            $dependsKey = trim((string) ($row['depends_on_field_key'] ?? ''));
            if (!isset($this->fieldIds[$fieldKey])) { $errors[] = "field_dependencies[$i] references unknown field: $fieldKey."; continue; }
            if (!isset($this->fieldIds[$dependsKey])) { $errors[] = "field_dependencies[$i] references unknown dependency field: $dependsKey."; continue; }
            $exists = DB::table('iso_catalog_field_dependencies')
                ->where('field_id', $this->fieldIds[$fieldKey])
                ->where('depends_on_field_id', $this->fieldIds[$dependsKey])
                ->where('dependency_type', (string) ($row['dependency_type'] ?? 'required_when'))
                ->exists();
            if ($exists) { $errors[] = "Duplicate field dependency: $fieldKey -> $dependsKey."; continue; }
            DB::table('iso_catalog_field_dependencies')->insert([
                'field_id' => $this->fieldIds[$fieldKey],
                'depends_on_field_id' => $this->fieldIds[$dependsKey],
                'dependency_type' => (string) ($row['dependency_type'] ?? 'required_when'),
                'expression' => (string) ($row['expression'] ?? ''),
                'parameters' => isset($row['parameters']) ? json_encode($row['parameters'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $counts['field_dependencies']++;
        }
    }

    private function fieldAttributes(array $row): array
    {
        $attributes = [];
        foreach ([
            'technical_key', 'label_key', 'label_en', 'data_type', 'required_rule', 'required_condition',
            'validation_parameters', 'reusable_scope', 'locale_coverage', 'rtl_rendering', 'module_key',
            'standard_code', 'edition_applicability', 'lookup_key', 'relation_target', 'legacy_key',
            'clause_verification', 'verification_level', 'permission_family', 'edit_permission',
            'record_scope_rule', 'report_usage', 'greek_key', 'help_key', 'help_source_en',
            'greek_coverage', 'notes', 'display_order', 'default_value', 'editable', 'visibility_rule',
            'lookup_source', 'reporting_meta', 'import_export_key', 'version', 'audit_required',
            'write_policy', 'import_api_rule',
        ] as $column) {
            if (array_key_exists($column, $row)) $attributes[$column] = $row[$column];
        }
        $attributes['technical_key'] = (string) $attributes['technical_key'];
        $attributes['label_key'] = (string) $attributes['label_key'];
        $attributes['data_type'] = (string) $attributes['data_type'];
        $attributes['required_rule'] = (string) ($attributes['required_rule'] ?? 'optional');
        $attributes['reusable_scope'] = (string) ($attributes['reusable_scope'] ?? 'module');
        $attributes['locale_coverage'] = $attributes['locale_coverage'] ?? null;
        $attributes['rtl_rendering'] = (bool) ($attributes['rtl_rendering'] ?? false);
        $attributes['display_order'] = (int) ($attributes['display_order'] ?? 0);
        $attributes['editable'] = (bool) ($attributes['editable'] ?? true);
        $attributes['version'] = (int) ($attributes['version'] ?? 1);
        $attributes['audit_required'] = (bool) ($attributes['audit_required'] ?? true);
        $attributes['write_policy'] = (string) ($attributes['write_policy'] ?? 'ordinary');
        $attributes['import_api_rule'] = (string) ($attributes['import_api_rule'] ?? 'validate_as_user_input');
        return $attributes;
    }

    private function editionKey(?string $code, int $year): string
    {
        return trim((string) $code) . ':' . $year;
    }

    private function clauseKey(?string $code, int $year, string $number): string
    {
        return $this->editionKey($code, $year) . ':' . trim($number);
    }
}

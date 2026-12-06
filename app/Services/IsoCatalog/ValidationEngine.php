<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoCatalogField;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Closure;

/** Declarative M11 validation interpreter. It never compiles or executes PHP. */
class ValidationEngine
{
    /** Resolver supplied by the M13 record repository: fn(field,module,value,recordId,scope): bool. */
    public function __construct(private readonly ?Closure $uniqueValueExists = null) {}

    /** Validate request attributes against catalog fields; throws Laravel ValidationException on failure. */
    public function validate(array $data, iterable $fields, ?string $moduleKey = null, ?int $recordId = null): array
    {
        $rules = []; $messages = [];
        if (!is_array($fields)) $fields = iterator_to_array($fields);
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) throw new InvalidArgumentException('Fields must be IsoCatalogField models.');
            $key = $field->technical_key;
            $params = (array)($field->validation_parameters ?? []);
            $fieldRules = [];
            $condition = $field->required_condition;
            $required = $field->required_rule === 'always'
                || ($field->required_rule === 'conditional' && $condition && $this->evaluateExpression($condition, $data, $moduleKey));
            $dependencyProhibited = false;
            foreach ($field->dependencies ?? [] as $dependency) {
                $type = (string) ($dependency->pivot->dependency_type ?? '');
                if (!in_array($type, ['required_when', 'excludes'], true)) continue;
                $matches = $this->evaluateExpression((string)$dependency->pivot->expression, $data, $moduleKey);
                if ($type === 'required_when' && $matches) $required = true;
                if ($type === 'excludes' && $matches) $dependencyProhibited = true;
            }

            foreach ($field->validationRules as $catalogRule) {
                if ($catalogRule->status !== 'active') continue;
                $id = $catalogRule->rule_id;
                $ruleParams = array_merge(self::decodeJson($catalogRule->pivot?->parameters ?? []), (array)($params[$id] ?? []));
                if ($id === 'VR-005' && empty($ruleParams['lookup_set']) && $field->lookup_key) $ruleParams['lookup_set'] = $field->lookup_key;
                if ($id === 'VR-026' && empty($ruleParams['target'])) {
                    $ruleParams['target'] = $field->relation_target ?: (preg_match('/^relation:(users|departments|processes)$/', $field->data_type, $match) ? $match[1] : '');
                }
                $this->appendRule($fieldRules, $key, $field, $id, $ruleParams, $data, $moduleKey, $recordId);
            }
            if ($dependencyProhibited) array_unshift($fieldRules, 'prohibited');
            if ($required) array_unshift($fieldRules, 'required'); else array_unshift($fieldRules, 'nullable');
            $rules[$key] = $fieldRules;
        }

        $validator = Validator::make($data, $rules, $messages);
        if ($validator->fails()) throw new ValidationException($validator);
        return $this->normalizeCalculatedValues($validator->validated(), $fields);
    }

    /** Full VR-028 re-verification; server recalculates and rejects mismatch. */
    public function validateVR028(array $data, iterable $fields, ?string $moduleKey = null): array
    {
        return $this->normalizeCalculatedValues($data, $fields, true);
    }

    /**
     * Server-side authority for VR-028 calculated values.
     *
     * A supplied calculated value that does not match the product/band is
     * rejected when $rejectMismatch is true; otherwise the server overwrites it
     * with the recalculated value. A missing value is always filled in by the
     * server, never trusted from the client.
     */
    public function normalizeCalculatedValues(array $data, iterable $fields, bool $rejectMismatch = false): array
    {
        if (!is_array($fields)) $fields = iterator_to_array($fields);
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) continue;
            $params = $this->calculatedParams($field);
            if ($params === null) continue;
            $key = $field->technical_key;
            $items = $this->registerItems($data[$key] ?? null);
            if (!$items) continue;
            $messages = [];
            foreach ($items as $index => &$item) {
                if (!is_array($item)) continue;
                $mismatches = $this->calculatedMismatches($item, $params);
                if ($mismatches) {
                    $messages = array_merge($messages, $mismatches);
                }
                $item = $this->withCalculatedValues($item, $params);
                $items[$index] = $item;
            }
            unset($item);
            if ($messages && $rejectMismatch) throw ValidationException::withMessages([$key => array_values(array_unique($messages))]);
            $data[$key] = $items;
        }
        return $data;
    }

    /** @return array<int, array<string, mixed>> */
    private function registerItems($value): array
    {
        if (is_string($value)) $value = json_decode($value, true);
        if (!is_array($value)) return [];
        if (!array_is_list($value)) $value = [$value];
        return array_values(array_filter($value, 'is_array'));
    }

    private function calculatedParams(IsoCatalogField $field): ?array
    {
        foreach ($field->validationRules as $catalogRule) {
            if ($catalogRule->rule_id !== 'VR-028') continue;
            return array_merge(
                self::decodeJson($catalogRule->pivot?->parameters ?? []),
                (array)(((array)($field->validation_parameters ?? []))['VR-028'] ?? [])
            );
        }
        return null;
    }

    /** Compute every declared calculated field; this is the only authority. */
    private function withCalculatedValues(array $item, array $params): array
    {
        $likelihood = $item['likelihood'] ?? null;
        $impact = $item['impact'] ?? null;
        if (!is_numeric($likelihood) || !is_numeric($impact)) return $item;
        $score = (($params['scoring_rule'] ?? 'multiply') === 'add')
            ? ((int)$likelihood + (int)$impact)
            : ((int)$likelihood * (int)$impact);
        foreach ((array)($params['calculated_fields'] ?? []) as $declaration) {
            if (!is_array($declaration) || empty($declaration['field'])) continue;
            $name = (string)$declaration['field'];
            if (!empty($declaration['bands'])) {
                $item[$name] = $this->bandValue($score, (array)$declaration['bands']);
            } elseif (($declaration['source'] ?? null) === 'risk_score' && isset($item['risk_score'])) {
                $item[$name] = (int)$item['risk_score'];
            } else {
                $item[$name] = $score;
            }
        }
        return $item;
    }

    /** @return array<int, string> */
    private function calculatedMismatches(array $item, array $params): array
    {
        if (!isset($item['likelihood'], $item['impact']) || !is_numeric($item['likelihood']) || !is_numeric($item['impact'])) return [];
        $scale = max(1, (int)($params['likelihood_scale'] ?? 5));
        $impactScale = max(1, (int)($params['impact_scale'] ?? 5));
        $messages = [];
        if ((int)$item['likelihood'] < 1 || (int)$item['likelihood'] > $scale) $messages[] = __('flinkiso.validation.calculated_value') . ': likelihood';
        if ((int)$item['impact'] < 1 || (int)$item['impact'] > $impactScale) $messages[] = __('flinkiso.validation.calculated_value') . ': impact';
        $expected = $this->withCalculatedValues($item, $params);
        foreach ((array)($params['calculated_fields'] ?? []) as $declaration) {
            if (!is_array($declaration) || empty($declaration['field'])) continue;
            $name = (string)$declaration['field'];
            if (!array_key_exists($name, $item)) continue;
            $actual = $item[$name];
            $wanted = $expected[$name] ?? null;
            $same = is_int($wanted) || is_float($wanted) ? (int)$actual === (int)$wanted : (string)$actual === (string)$wanted;
            if (!$same) $messages[] = __('flinkiso.validation.calculated_value') . ': ' . $name;
        }
        return array_values(array_unique($messages));
    }

    private function bandValue(int $score, array $bands): ?string
    {
        usort($bands, fn ($a, $b) => ((int)($a['max_score'] ?? 0)) <=> ((int)($b['max_score'] ?? 0)));
        foreach ($bands as $band) {
            if ($score <= (int)($band['max_score'] ?? PHP_INT_MAX)) return (string)($band['value'] ?? '');
        }
        return null;
    }

    /** Safe, allow-listed grammar: function_name(comma,separated,tokens), no nesting/operators/quotes. */
    public function evaluateExpression(string $expression, array $data, ?string $moduleKey = null): bool
    {
        if (!preg_match('/^([a-z][a-z0-9_]*)\(([A-Za-z0-9_., -]*)\)$/D', trim($expression), $m)) {
            throw new InvalidArgumentException('Unsupported catalog condition expression.');
        }
        $fn = $m[1]; $args = array_map('trim', explode(',', $m[2]));
        if (in_array('', $args, true)) throw new InvalidArgumentException('Empty condition argument.');
        if ($fn === 'status_in') return in_array((string)($data['common_status'] ?? ''), $args, true);
        if ($fn === 'module_in') return $moduleKey !== null && in_array($moduleKey, $args, true);
        if ($fn === 'required_unless_set' && count($args) === 1) return !$this->hasValue($data[$args[0]] ?? null);
        if ($fn === 'set_together' && count($args) === 1) return $this->hasValue($data[$args[0]] ?? null);
        if (preg_match('/^([a-z][a-z0-9_]*)_in$/', $fn, $match)) {
            return in_array((string)($data[$match[1]] ?? ''), $args, true);
        }
        throw new InvalidArgumentException('Condition function is not allowed by the M11 grammar.');
    }

    private function appendRule(array &$rules, string $key, IsoCatalogField $field, string $id, array $p, array $data, ?string $module, ?int $recordId): void
    {
        switch ($id) {
            case 'VR-001': break; // requiredness comes from required_rule / VR-013 expression
            case 'VR-002': $rules[] = 'max:' . max(1, (int)($p['max'] ?? $this->lengthFromType($key, $field))); break;
            case 'VR-003': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['min'] ?? -999999999) . ',' . ($p['max'] ?? 999999999); break;
            case 'VR-004': $format = (string)($p['format'] ?? 'Y-m-d'); $rules[] = function ($attribute, $value, $fail) use ($format) { if (!$this->validDate((string)$value, $format)) $fail(__('flinkiso.validation.date_invalid')); }; break;
            case 'VR-005': $lookupKey = (string)($p['lookup_set'] ?? ''); $activeOnly = (bool)($p['active_only'] ?? true); $rules[] = function ($attribute, $value, $fail) use ($lookupKey, $activeOnly) { $q = DB::table('iso_catalog_lookup_values')->join('iso_catalog_lookups', 'iso_catalog_lookups.id', '=', 'iso_catalog_lookup_values.lookup_id')->where('iso_catalog_lookups.technical_key', $lookupKey)->where('iso_catalog_lookup_values.value_key', (string)$value); if ($activeOnly) $q->where('iso_catalog_lookups.is_active', true)->where('iso_catalog_lookup_values.is_active', true); if (!$q->exists()) $fail(__('flinkiso.validation.lookup_invalid')); }; break;
            case 'VR-006': $rules[] = 'integer'; if (isset($p['min'])) $rules[] = 'min:' . $p['min']; if (isset($p['max'])) $rules[] = 'max:' . $p['max']; break;
            case 'VR-007': $scale = max(0, min(12, (int)($p['scale'] ?? 4))); $rules[] = 'numeric'; $rules[] = function ($attribute, $value, $fail) use ($scale) { if (is_numeric($value) && strlen(rtrim(substr(strrchr((string)$value, '.') ?: '', 1), '0')) > $scale) $fail(__('flinkiso.validation.decimal_precision')); }; break;
            case 'VR-008': $rules[] = 'email'; if (isset($p['max'])) $rules[] = 'max:' . (int)$p['max']; break;
            case 'VR-009': $pattern = (string)($p['pattern'] ?? '^[A-Za-z0-9._-]+$'); if (strlen($pattern) > 200 || @preg_match('/' . str_replace('/', '\\/', $pattern) . '/D', '') === false) throw new InvalidArgumentException('Invalid catalog key-format pattern.'); $rules[] = 'regex:/' . str_replace('/', '\\/', $pattern) . '/D'; if (isset($p['max'])) $rules[] = 'max:' . (int)$p['max']; break;
            case 'VR-010': $rules[] = function ($attribute, $value, $fail) use ($p) { $files = is_array($value) ? $value : [$value]; if (count($files) > (int)($p['max_files'] ?? 5)) { $fail(__('flinkiso.validation.attachment')); return; } foreach ($files as $file) { if ($file instanceof \Illuminate\Http\UploadedFile && ($file->getSize() > (int)($p['max_size_mb'] ?? 20) * 1024 * 1024 || !in_array($file->getMimeType(), (array)($p['allowed_mime'] ?? []), true))) { $fail(__('flinkiso.validation.attachment')); return; } } }; break;
            case 'VR-011': if (($p['unit'] ?? '') === 'items') $rules[] = 'array'; else $rules[] = 'string'; if (isset($p['min'])) $rules[] = 'min:' . $p['min']; if (isset($p['max'])) $rules[] = 'max:' . $p['max']; break;
            case 'VR-012': case 'VR-013': if ($id === 'VR-013' && !empty($p['condition']) && $this->evaluateExpression((string)$p['condition'], $data, $module)) $rules[] = 'required'; break;
            case 'VR-014': break; // retired in M11; never enforce separately
            case 'VR-015': $timezone = (string)($p['timezone'] ?? config('app.timezone')); $allowToday = (bool)($p['allow_today'] ?? true); $rules[] = function ($attribute, $value, $fail) use ($timezone, $allowToday) { try { $date = \Carbon\Carbon::parse($value, $timezone)->startOfDay(); $today = now($timezone)->startOfDay(); if ($date->greaterThan($today) || (!$allowToday && $date->equalTo($today))) $fail(__('flinkiso.validation.date_not_future')); } catch (\Throwable $e) { $fail(__('flinkiso.validation.date_invalid')); } }; break;
            case 'VR-016': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['scale_min'] ?? 0) . ',' . ($p['scale_max'] ?? 100); break;
            case 'VR-017': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['min'] ?? 0) . ',' . ($p['max'] ?? 100); break;
            case 'VR-018': $rules[] = 'date_format:' . ($p['format'] ?? 'Y-m-d'); break;
            case 'VR-019': $rules[] = 'numeric'; if (isset($p['min'])) $rules[] = 'min:' . $p['min']; break;
            case 'VR-020': $rules[] = function ($attribute, $value, $fail) use ($p) { $q = DB::table('users')->where('users.id', $value); if (Schema::hasColumn('users', 'status')) $q->where('users.status', 'active'); $roles = (array)($p['allowed_roles'] ?? []); if ($roles) $q->join('roles', 'roles.id', '=', 'users.role_id')->whereIn('roles.name', $roles); if (!$q->exists()) $fail(__('flinkiso.validation.role_scoped_user')); }; break;
            case 'VR-021': $reference = (string)($p['reference_field'] ?? ''); $equal = (bool)($p['allow_equal'] ?? true); $rules[] = function ($attribute, $value, $fail) use ($data, $reference, $equal) { if (!$this->hasValue($value) || !$this->hasValue($data[$reference] ?? null)) return; try { $a = \Carbon\Carbon::parse($value); $b = \Carbon\Carbon::parse($data[$reference]); if ($equal ? $a->lt($b) : $a->lte($b)) $fail(__('flinkiso.validation.date_order')); } catch (\Throwable $e) { $fail(__('flinkiso.validation.date_invalid')); } }; break;
            case 'VR-022': $scope = (array)($p['unique_scope'] ?? ['module', 'organisation']); $rules[] = function ($attribute, $value, $fail) use ($key, $module, $recordId, $scope) { if (!$this->uniqueValueExists) { $fail(__('flinkiso.validation.unique_unavailable')); return; } if (($this->uniqueValueExists)($key, $module, $value, $recordId, $scope)) $fail(__('flinkiso.validation.unique')); }; break;
            case 'VR-023': $max = (int)($p['max_bytes'] ?? 1048576); $rules[] = function ($attribute, $value, $fail) use ($max) { $decoded = is_array($value) ? $value : json_decode((string)$value, true); if (!is_array($decoded) || strlen(json_encode($decoded)) > $max) $fail(__('flinkiso.validation.json')); }; break;
            case 'VR-024': $rules[] = 'regex:/^[0-9+(). -]{5,32}$/'; break;
            case 'VR-025': $rules[] = 'url'; break;
            case 'VR-026': $target = (string)($p['target'] ?? ''); $table = ['users' => 'users', 'departments' => 'departments', 'processes' => 'processes'][$target] ?? null; $rules[] = function ($attribute, $value, $fail) use ($table, $p) { if (!$table) { $fail(__('flinkiso.validation.relation')); return; } $q = DB::table($table)->where('id', $value); if (($p['active_only'] ?? true) && DB::getSchemaBuilder()->hasColumn($table, 'is_active')) $q->where('is_active', true); if (DB::getSchemaBuilder()->hasColumn($table, 'deleted_at')) $q->whereNull('deleted_at'); if (!$q->exists()) $fail(__('flinkiso.validation.relation')); }; break;
            case 'VR-027': $reference = (string)($p['reference_field'] ?? 'common_created_by'); $rules[] = 'different:' . $reference; break;
            case 'VR-028': $rules[] = function ($attribute, $value, $fail) use ($p) { foreach ($this->registerItems($value) as $item) { foreach ($this->calculatedMismatches($item, $p) as $message) $fail($message); } }; break;
            default: throw new InvalidArgumentException("Unsupported catalog validation rule {$id}.");
        }
    }

    private function validDate(string $value, string $format): bool
    {
        $date = \DateTime::createFromFormat('!' . $format, $value);
        return $date !== false && $date->format($format) === $value;
    }

    private function lengthFromType(string $key, IsoCatalogField $field): int
    {
        return preg_match('/^string:(\d+)$/', (string)$field->data_type, $match) ? (int)$match[1] : 5000;
    }
    private function hasValue($value): bool { return !($value === null || $value === ''); }

    private static function decodeJson($value): array
    {
        if (is_array($value)) return $value;
        if (!is_string($value) || $value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }
}

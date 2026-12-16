<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoCatalogField;
use App\Services\FlinkISO\ReferenceData\ReferenceTableResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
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
                $this->appendRule($fieldRules, $key, $field, $id, $ruleParams, $data, $moduleKey, $recordId, $messages);
            }
            if ($dependencyProhibited) {
                array_unshift($fieldRules, 'prohibited');
                $messages[$key . '.prohibited'] = $this->message('dependency', ['field' => $this->fieldLabel($key)]);
            }
            if ($required) {
                array_unshift($fieldRules, 'required');
                $messages[$key . '.required'] = $this->message('required', ['field' => $this->fieldLabel($key)]);
            } else {
                array_unshift($fieldRules, 'nullable');
            }
            // Attach field label for any Laravel replacement.
            $messages[$key . '.max'] = $messages[$key . '.max'] ?? $this->message('max_length', ['field' => $this->fieldLabel($key)]);
            $messages[$key . '.between'] = $messages[$key . '.between'] ?? $this->message('numeric_range', ['field' => $this->fieldLabel($key)]);
            $messages[$key . '.numeric'] = $messages[$key . '.numeric'] ?? $this->message('numeric_range', ['field' => $this->fieldLabel($key)]);
            $messages[$key . '.integer'] = $messages[$key . '.integer'] ?? $this->message('integer', ['field' => $this->fieldLabel($key), 'min' => '1', 'max' => 'PHP_INT_MAX']);
            $messages[$key . '.min'] = $messages[$key . '.min'] ?? $this->message('integer', ['field' => $this->fieldLabel($key), 'min' => '', 'max' => '']);
            $messages[$key . '.different'] = $messages[$key . '.different'] ?? $this->message('different_user', ['field' => $this->fieldLabel($key), 'reference_field' => '', 'reason_min_length' => '10']);
            $messages[$key . '.regex'] = $messages[$key . '.regex'] ?? $this->message('key_format', ['field' => $this->fieldLabel($key), 'max' => '']);
            $messages[$key . '.email'] = $messages[$key . '.email'] ?? $this->message('email', ['field' => $this->fieldLabel($key)]);
            $messages[$key . '.date_format'] = $messages[$key . '.date_format'] ?? $this->message('iso_date', ['field' => $this->fieldLabel($key)]);
            $messages[$key . '.url'] = $messages[$key . '.url'] ?? $this->message('url', ['field' => $this->fieldLabel($key)]);
            $messages[$key . '.array'] = $messages[$key . '.array'] ?? $this->message('min_max', ['field' => $this->fieldLabel($key), 'min' => '', 'max' => '']);
            $messages[$key . '.string'] = $messages[$key . '.string'] ?? $this->message('max_length', ['field' => $this->fieldLabel($key), 'max' => '']);
            $rules[$key] = $fieldRules;
        }

        $validator = Validator::make($data, $rules, $messages, $this->attributes($fields));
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
            $items = $this->registerItems($data[$key] ?? null, $key);
            if (!$items) continue;
            $messages = [];
            foreach ($items as $index => &$item) {
                $mismatches = $this->calculatedMismatches($item, $params, $key);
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
    private function registerItems($value, string $fieldKey = 'record_data'): array
    {
        // An absent register is not an error: VR-028 only applies when values exist.
        if ($value === null) return [];
        if (is_string($value)) {
            $value = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw ValidationException::withMessages([$fieldKey => 'Register must contain valid JSON: ' . json_last_error_msg()]);
            }
        }
        if (!is_array($value)) throw ValidationException::withMessages([$fieldKey => 'Register must be an array of objects.']);
        if (!array_is_list($value)) $value = [$value];
        foreach ($value as $index => $item) {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                throw ValidationException::withMessages([$fieldKey => "Register item {$index} must be an object; non-object entries are rejected."]);
            }
        }
        return array_values($value);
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
    private function calculatedMismatches(array $item, array $params, string $field = ''): array
    {
        if (!isset($item['likelihood'], $item['impact']) || !is_numeric($item['likelihood']) || !is_numeric($item['impact'])) return [];
        $scale = max(1, (int)($params['likelihood_scale'] ?? 5));
        $impactScale = max(1, (int)($params['impact_scale'] ?? 5));
        $messages = [];

        $likelihood = (float) $item['likelihood'];
        $impact = (float) $item['impact'];
        if (floor($likelihood) !== $likelihood || $likelihood < 1 || $likelihood > $scale) {
            $messages[] = $this->message('calculated_value', ['field' => $this->fieldLabel($field ?: 'likelihood'), 'rule_id' => 'VR-028', 'expected' => '1..' . $scale, 'actual' => (string)$item['likelihood']]);
        }
        if (floor($impact) !== $impact || $impact < 1 || $impact > $impactScale) {
            $messages[] = $this->message('calculated_value', ['field' => $this->fieldLabel($field ?: 'impact'), 'rule_id' => 'VR-028', 'expected' => '1..' . $impactScale, 'actual' => (string)$item['impact']]);
        }

        $expected = $this->withCalculatedValues($item, $params);
        foreach ((array)($params['calculated_fields'] ?? []) as $declaration) {
            if (!is_array($declaration) || empty($declaration['field'])) continue;
            $name = (string)$declaration['field'];
            if (!array_key_exists($name, $item)) continue;
            $actual = $item[$name];
            $wanted = $expected[$name] ?? null;
            $same = (is_int($wanted) || is_float($wanted))
                ? ((is_int($actual) || is_float($actual) || (is_string($actual) && is_numeric($actual))) && (float)$actual === (float)$wanted)
                : $actual === $wanted;
            if (!$same) {
                $wantedSummary = is_scalar($wanted) || $wanted === null ? (string)$wanted : json_encode($wanted);
                if ($name === 'risk_score' && isset($expected['risk_score'], $expected['risk_level'])) {
                    $wantedSummary = $expected['risk_score'] . '/' . $expected['risk_level'];
                }
                if ($name === 'risk_score' && isset($expected['risk_score']) && !isset($expected['risk_level'])) {
                    $wantedSummary = (string)$expected['risk_score'];
                }
                $actualSummary = is_scalar($actual) || $actual === null ? (string)$actual : json_encode($actual);
                $messages[] = $this->message('calculated_value', [
                    'field' => $this->fieldLabel(($field ? $field . '.' : '') . $name),
                    'rule_id' => 'VR-028',
                    'expected' => $wantedSummary,
                    'actual' => $actualSummary,
                ]);
            }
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

    private function appendRule(array &$rules, string $key, IsoCatalogField $field, string $id, array $p, array $data, ?string $module, ?int $recordId, array &$messages): void
    {
        switch ($id) {
            case 'VR-001': break; // requiredness comes from required_rule / VR-013 expression
            case 'VR-002': $rules[] = 'max:' . max(1, (int)($p['max'] ?? $this->lengthFromType($key, $field))); break;
            case 'VR-003': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['min'] ?? -999999999) . ',' . ($p['max'] ?? 999999999); break;
            case 'VR-004': $format = (string)($p['format'] ?? 'Y-m-d'); $rules[] = function ($attribute, $value, $fail) use ($format) { if (!$this->validDate((string)$value, $format)) $fail($this->message('date_valid', ['field' => $this->fieldLabel($attribute), 'format' => $format])); }; break;
            case 'VR-005': $lookupKey = (string)($p['lookup_set'] ?? ''); $activeOnly = (bool)($p['active_only'] ?? true); $rules[] = function ($attribute, $value, $fail) use ($lookupKey, $activeOnly) { $q = DB::table('iso_catalog_lookup_values')->join('iso_catalog_lookups', 'iso_catalog_lookups.id', '=', 'iso_catalog_lookup_values.lookup_id')->where('iso_catalog_lookups.technical_key', $lookupKey)->where('iso_catalog_lookup_values.value_key', (string)$value); if ($activeOnly) $q->where('iso_catalog_lookups.is_active', true)->where('iso_catalog_lookup_values.is_active', true); if (!$q->exists()) $fail($this->message('valid_lookup', ['field' => $this->fieldLabel($attribute), 'lookup_set' => $lookupKey])); }; break;
            case 'VR-006': $rules[] = 'integer'; if (isset($p['min'])) $rules[] = 'min:' . $p['min']; if (isset($p['max'])) $rules[] = 'max:' . $p['max']; break;
            case 'VR-007': $scale = max(0, min(12, (int)($p['scale'] ?? 4))); $precision = max(18, (int)($p['precision'] ?? 18)); $rules[] = 'numeric'; $rules[] = function ($attribute, $value, $fail) use ($scale, $precision) { if (is_numeric($value) && strlen(rtrim(substr(strrchr((string)$value, '.') ?: '', 1), '0')) > $scale) $fail($this->message('decimal_precision', ['field' => $this->fieldLabel($attribute), 'scale' => $scale, 'precision' => $precision])); }; break;
            case 'VR-008': $rules[] = 'email'; if (isset($p['max'])) $rules[] = 'max:' . (int)$p['max']; break;
            case 'VR-009': $pattern = (string)($p['pattern'] ?? '^[A-Za-z0-9._-]+$'); if (strlen($pattern) > 200 || @preg_match('/' . str_replace('/', '\\/', $pattern) . '/D', '') === false) throw new InvalidArgumentException('Invalid catalog key-format pattern.'); $rules[] = 'regex:/' . str_replace('/', '\\/', $pattern) . '/D'; if (isset($p['max'])) $rules[] = 'max:' . (int)$p['max']; break;
            case 'VR-010': $rules[] = function ($attribute, $value, $fail) use ($p) { $files = is_array($value) ? $value : [$value]; if (count($files) > (int)($p['max_files'] ?? 5)) { $fail($this->message('attachment', ['field' => $this->fieldLabel($attribute), 'allowed_mime' => implode('; ', (array)($p['allowed_mime'] ?? [])), 'max_size_mb' => (int)($p['max_size_mb'] ?? 20), 'max_files' => (int)($p['max_files'] ?? 5)])); return; } foreach ($files as $file) { if ($file instanceof \Illuminate\Http\UploadedFile && ($file->getSize() > (int)($p['max_size_mb'] ?? 20) * 1024 * 1024 || !in_array($file->getMimeType(), (array)($p['allowed_mime'] ?? []), true))) { $fail($this->message('attachment', ['field' => $this->fieldLabel($attribute), 'allowed_mime' => implode('; ', (array)($p['allowed_mime'] ?? [])), 'max_size_mb' => (int)($p['max_size_mb'] ?? 20), 'max_files' => (int)($p['max_files'] ?? 5)])); return; } } }; break;
            case 'VR-011': if (($p['unit'] ?? '') === 'items') $rules[] = 'array'; else $rules[] = 'string'; if (isset($p['min'])) $rules[] = 'min:' . $p['min']; if (isset($p['max'])) $rules[] = 'max:' . $p['max']; break;
            case 'VR-012': case 'VR-013': if ($id === 'VR-013' && !empty($p['condition']) && $this->evaluateExpression((string)$p['condition'], $data, $module)) $rules[] = 'required'; break;
            case 'VR-014': break; // retired in M11; never enforce separately
            case 'VR-015': $timezone = $this->resolveTimezone((string)($p['timezone'] ?? config('app.timezone', 'UTC'))); $allowToday = (bool)($p['allow_today'] ?? true); $format = (string)($p['format'] ?? 'Y-m-d'); $rules[] = function ($attribute, $value, $fail) use ($timezone, $allowToday, $format) { try { $date = \Carbon\Carbon::parse($value, $timezone)->startOfDay(); $today = now($timezone)->startOfDay(); if ($date->greaterThan($today) || (!$allowToday && $date->equalTo($today))) $fail($this->message('date_not_future', ['field' => $this->fieldLabel($attribute), 'today' => now($timezone)->toDateString(), 'timezone' => $timezone])); } catch (\Throwable $e) { $fail($this->message('date_valid', ['field' => $this->fieldLabel($attribute), 'format' => $format])); } }; break;
            case 'VR-016': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['scale_min'] ?? 0) . ',' . ($p['scale_max'] ?? 100); break;
            case 'VR-017': $rules[] = 'numeric'; $rules[] = 'between:' . ($p['min'] ?? 0) . ',' . ($p['max'] ?? 100); break;
            case 'VR-018': $format = (string)($p['format'] ?? 'Y-m-d'); $rules[] = 'date_format:' . $format; $messages[$key . '.date_format'] = $this->message('iso_date', ['field' => $this->fieldLabel($key)]); break;
            case 'VR-019': $rules[] = 'numeric'; if (isset($p['min'])) $rules[] = 'min:' . $p['min']; break;
            case 'VR-020': $rules[] = function ($attribute, $value, $fail) use ($p) { $q = DB::table('users')->where('users.id', $value); if (Schema::hasColumn('users', 'status')) $q->where('users.status', 'active'); $roles = (array)($p['allowed_roles'] ?? []); if ($roles) $q->join('roles', 'roles.id', '=', 'users.role_id')->whereIn('roles.name', $roles); if (!$q->exists()) $fail($this->message('role_scoped_user', ['field' => $this->fieldLabel($attribute), 'allowed_roles' => implode(', ', $roles)])); }; break;
            case 'VR-021': $reference = (string)($p['reference_field'] ?? ''); $equal = (bool)($p['allow_equal'] ?? true); $format = (string)($p['format'] ?? 'Y-m-d'); $rules[] = function ($attribute, $value, $fail) use ($data, $reference, $equal, $format) { if (!$this->hasValue($value) || !$this->hasValue($data[$reference] ?? null)) return; try { $a = \Carbon\Carbon::parse($value); $b = \Carbon\Carbon::parse($data[$reference]); if ($equal ? $a->lt($b) : $a->lte($b)) $fail($this->message('date_order', ['field' => $this->fieldLabel($attribute), 'reference_field' => $this->fieldLabel($reference), 'reference_date' => (string)($data[$reference] ?? '')])); } catch (\Throwable $e) { $fail($this->message('date_valid', ['field' => $this->fieldLabel($attribute), 'format' => $format])); } }; break;
            case 'VR-022': $scope = (array)($p['unique_scope'] ?? ['module', 'organisation']); $rules[] = function ($attribute, $value, $fail) use ($key, $module, $recordId, $scope) { if (!$this->uniqueValueExists) { $fail($this->message('unique_in_scope', ['field' => $this->fieldLabel($attribute), 'scope' => implode(', ', $scope)])); return; } if (($this->uniqueValueExists)($key, $module, $value, $recordId, $scope)) $fail($this->message('unique_in_scope', ['field' => $this->fieldLabel($attribute), 'scope' => implode(', ', $scope)])); }; break;
            case 'VR-023': $rules[] = function ($attribute, $value, $fail) use ($field, $p) { $errors = $this->jsonSchemaErrors($field, $p, $value); if ($errors) $fail($this->message('json_schema', ['field' => $this->fieldLabel($attribute), 'schema_ref' => (string)($p['schema_ref'] ?? ''), 'schema_version' => (string)($p['schema_version'] ?? ''), 'error' => implode('; ', array_slice($errors, 0, 5))])); }; break;
            case 'VR-024': $rules[] = 'regex:/^[0-9+(). -]{5,32}$/'; break;
            case 'VR-025': $rules[] = 'url'; break;
            case 'VR-026': $target = (string)($p['target'] ?? ''); $table = ['users' => 'users', 'departments' => 'departments', 'processes' => 'processes'][$target] ?? null; $rules[] = function ($attribute, $value, $fail) use ($table, $p, $target) { if (!$table) { $fail($this->message('valid_relation', ['field' => $this->fieldLabel($attribute), 'target' => $target])); return; } $resolver = app(ReferenceTableResolver::class); $schema = $resolver->schema($table); $q = $resolver->table($table)->where('id', $value); if (($p['active_only'] ?? true) && $schema->hasColumn($table, 'is_active')) $q->where('is_active', true); if ($schema->hasColumn($table, 'soft_delete')) $q->where(function ($soft) { $soft->where('soft_delete', 0)->orWhereNull('soft_delete'); }); elseif ($schema->hasColumn($table, 'deleted_at')) $q->whereNull('deleted_at'); if (!$q->exists()) $fail($this->message('valid_relation', ['field' => $this->fieldLabel($attribute), 'target' => $table ?: $target])); }; break;
            case 'VR-027': $reference = (string)($p['reference_field'] ?? 'common_created_by'); $rules[] = function ($attribute, $value, $fail) use ($data, $reference) { if ($this->hasValue($value) && (string)$value === (string)($data[$reference] ?? null)) { $fail($this->message('different_user', ['field' => $this->fieldLabel($attribute), 'reference_field' => $this->fieldLabel($reference), 'reason_min_length' => 10])); } }; break;
            case 'VR-028': $rules[] = function ($attribute, $value, $fail) use ($p, $key) { foreach ($this->registerItems($value, $key) as $item) { foreach ($this->calculatedMismatches($item, $p, $key) as $message) $fail($message); } }; break;
            default: throw new InvalidArgumentException("Unsupported catalog validation rule {$id}.");
        }
    }

    /** Resolve flinkiso.validation.* with Laravel :placeholder interpolation; no raw key ever emitted. */
    private function message(string $key, array $replace = []): string
    {
        $translationKey = str_starts_with($key, 'flinkiso.') ? $key : 'flinkiso.validation.' . $key;
        foreach ($replace as $k => $v) {
            if ($k === 'allowed_mime' && is_array($v)) $replace[$k] = implode('; ', $v); elseif (is_array($v)) $replace[$k] = implode(', ', $v);
            if ($replace[$k] === null) $replace[$k] = '';
        }

        if (!Lang::has($translationKey)) {
            Log::warning('Missing flinkiso validation message key', ['key' => $translationKey]);
            $fallback = ucfirst(str_replace('_', ' ', $key)) . ' is invalid.';
            return $fallback;
        }

        return (string) __($translationKey, $replace);
    }

    private function interpolate(string $message, array $replace): string
    {
        foreach ($replace as $k => $v) {
            $message = str_replace(':' . $k, (string)$v, $message);
        }
        // Laravel already replaces known placeholders; scrub any leftovers to a readable form.
        return preg_replace('/:(field|max|min|format|lookup_set|target|depends_on|condition|today|timezone|scale|precision|scale_min|scale_max|allowed_mime|max_size_mb|max_files|allowed_roles|reference_field|reference_date|scope|schema_ref|schema_version|error|reason_min_length|expected|actual|rule_id)/', '', $message) ?? $message;
    }

    private function fieldLabel(string $key): string
    {
        if ($key === '') return 'field';
        $translationKey = 'flinkiso.fields.' . $key;
        if (Lang::has($translationKey)) return (string) __($translationKey);
        // nested keys like plan_risk_register.risk_score -> parent label + property
        if (str_contains($key, '.')) {
            $parts = explode('.', $key);
            $base = array_shift($parts);
            $baseKey = 'flinkiso.fields.' . $base;
            $baseLabel = Lang::has($baseKey) ? (string) __($baseKey) : ucwords(str_replace('_',' ',$base));
            return $baseLabel . '.' . implode('.', $parts);
        }
        return ucwords(str_replace('_', ' ', $key));
    }

    /** @param iterable<IsoCatalogField> $fields */
    private function attributes(iterable $fields): array
    {
        $attributes = [];
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) continue;
            $key = $field->technical_key;
            $attributes[$key] = $this->fieldLabel($key);
        }
        return $attributes;
    }

    private function validDate(string $value, string $format): bool
    {
        $date = \DateTime::createFromFormat('!' . $format, $value);
        return $date !== false && $date->format($format) === $value;
    }

    private function resolveTimezone(string $timezone): string
    {
        if (in_array($timezone, ['organisation_timezone', 'organization_timezone'], true)) {
            try {
                $configured = function_exists('getGeneralSettings') ? getGeneralSettings('default_time_zone') : null;
                $timezone = is_string($configured) && trim($configured) !== ''
                    ? $configured
                    : (string) config('app.timezone', 'UTC');
            } catch (\Throwable) {
                $timezone = (string) config('app.timezone', 'UTC');
            }
        }

        try {
            new \DateTimeZone($timezone);
            return $timezone;
        } catch (\Throwable) {
            return (string) config('app.timezone', 'UTC');
        }
    }

    /** @return list<string> */
    private function jsonSchemaErrors(IsoCatalogField $field, array $parameters, $value): array
    {
        $reference = (string) ($parameters['schema_ref'] ?? '');
        if (!preg_match('#^schemas/[A-Za-z0-9_.-]+\.json$#D', $reference)) return ['schema_ref is missing or invalid'];

        if (is_string($value)) {
            $raw = $value;
            $decoded = json_decode($value);
            if (json_last_error() !== JSON_ERROR_NONE) return ['invalid JSON: ' . json_last_error_msg()];
        } else {
            $raw = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($raw === false) return ['value cannot be encoded as JSON'];
            $decoded = json_decode($raw);
        }

        $maxBytes = max(1, (int) ($parameters['max_bytes'] ?? 1048576));
        if (strlen($raw) > $maxBytes) return ["JSON payload exceeds {$maxBytes} bytes"];

        $schema = null;
        if (Schema::hasTable('iso_catalog_json_schemas')) {
            $stored = DB::table('iso_catalog_json_schemas')
                ->where('field_id', $field->id)
                ->where('status', 'active')
                ->value('schema');
            if ($stored !== null) {
                $schema = is_array($stored) ? $stored : json_decode((string) $stored, true);
                if (!is_array($schema)) return ['active catalog schema is not valid JSON'];
            }
        }

        if ($schema === null) {
            $schemaPath = base_path('docs/' . $reference);
            if (!is_file($schemaPath)) return ["declared schema {$reference} is unavailable"];
            $schema = json_decode((string) file_get_contents($schemaPath), true);
            if (!is_array($schema)) return ["declared schema {$reference} is invalid JSON"];
        }

        $schemaId = (string) ($schema['$id'] ?? '');
        $schemaVersion = $schemaId !== '' ? substr(strrchr($schemaId, ':') ?: '', 1) : '';
        if (!empty($parameters['schema_version']) && $schemaVersion !== (string) $parameters['schema_version']) {
            return ["declared schema version {$parameters['schema_version']} does not match {$schemaVersion}"];
        }

        return app(JsonSchemaValidator::class)->errors($decoded, $schema);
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

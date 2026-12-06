<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M13.3 additive cross-field engine. Does not modify M12/M13.1/M13.2 classes,
 * does not add fields, does not add VR-029; `mutual_exclusivity` is a rule type
 * inside this engine (see conflict flag).
 */
class CrossFieldValidationEngine extends ValidationEngine
{
    public const MUTUAL_EXCLUSIVITY = 'mutual_exclusivity';

    public function __construct(
        ?\Closure $uniqueValueExists = null,
        private readonly ?SafeConditionParser $parser = null,
        private readonly ?ConditionCache $conditionCache = null,
        private readonly ?DependencyEngine $dependencyEngine = null,
    ) {
        parent::__construct($uniqueValueExists);
        $this->parser ??= new SafeConditionParser();
        $this->conditionCache ??= new ConditionCache();
        $this->dependencyEngine ??= new DependencyEngine($this->parser, $this->conditionCache);
    }

    /** Safe nested condition evaluator. No eval. */
    public function evaluateExpression(string $expression, array $data, ?string $moduleKey = null): bool
    {
        $expression = trim($expression);
        if ($expression === '') throw new \InvalidArgumentException('Unsupported catalog condition expression.');

        // Fast path: existing M12 simple grammar.
        if ($this->isSimpleM11Expression($expression)) {
            try { return parent::evaluateExpression($expression, $data, $moduleKey); } catch (\Throwable $e) { /* fall through */ }
        }

        $cache = $this->conditionCache ?? new ConditionCache();
        $ast = $cache->compiled($expression, fn (string $e) => ($this->parser ?? new SafeConditionParser())->parse($e));
        return ($this->parser ?? new SafeConditionParser())->evalNode($ast, $data, $moduleKey);
    }

    /** Cache compiled condition expressions; invalidate when catalog changes. */
    public function invalidateConditionCache(): void { $this->conditionCache?->flush(); }
    public function invalidateCatalog(): void { $this->conditionCache?->invalidateCatalog(); }

    /** @param iterable<IsoCatalogField> $fields */
    public function validate(array $data, iterable $fields, ?string $moduleKey = null, ?int $recordId = null): array
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $original = $fields;
        $fields = $this->withoutMutualExclusivityRules($fields);

        $validated = parent::validate($data, $fields, $moduleKey, $recordId);
        return $this->applyCrossField($validated, $original, $moduleKey);
    }

    /** @param iterable<IsoCatalogField> $fields */
    public function applyCrossField(array $data, iterable $fields, ?string $moduleKey = null): array
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $this->applyNumericComparisons($data, $fields, $moduleKey);
        $this->applyMutualExclusivity($data, $fields);
        return $this->applyDependencyChains($data, $fields, $moduleKey);
    }

    /** Cross-field numeric comparisons. Operators >= <= > < = !=. */
    public function applyNumericComparisons(array $data, iterable $fields, ?string $moduleKey = null): void
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $conditions = [];
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) continue;
            $key = $field->technical_key;
            if (!empty($field->required_condition)) $conditions[] = [$key, (string)$field->required_condition];
            // VR-013 conditions
            foreach ($field->validationRules ?? [] as $rule) {
                $p = $this->decodePivot($rule);
                if (!empty($p['condition'])) $conditions[] = [$key, (string)$p['condition']];
            }
        }
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) continue;
            if ($field->technical_key === 'perf_target_value') $conditions[] = ['perf_target_value', 'perf_target_value >= perf_metric_value'];
            if ($field->technical_key === 'plan_objective_target') $conditions[] = ['plan_objective_target', 'plan_objective_target >= 0'];
            if ($field->technical_key === 'env_aspect_significance_score') $conditions[] = ['env_aspect_significance_score', 'env_aspect_significance_score >= 1 AND env_aspect_significance_score <= 25'];
        }

        foreach ($conditions as [$fieldKey, $condition]) {
            if (!$this->containsComparison($condition)) continue;
            if (!$this->evaluateExpression($condition, $data, $moduleKey)) {
                $this->fail($fieldKey, 'flinkiso.validation.dependency', ['field' => $fieldKey, 'depends_on' => $condition]);
            }
        }
    }

    /** `mutual_exclusivity` rule type; mode=xor|set_together. No VR-029. */
    public function applyMutualExclusivity(array $data, iterable $fields): void
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $rules = [];

        // common_department XOR common_process (M13.3). Existing M11 `required_unless_set` still also applies through parent::validate.
        if ($this->hasField($fields, 'common_department') && $this->hasField($fields, 'common_process')) {
            $rules[] = ['fields' => ['common_department','common_process'], 'mode' => 'xor'];
        }

        // mon_calibration_date SET_TOGETHER mon_calibration_result.
        if ($this->hasField($fields, 'mon_calibration_date') || $this->hasField($fields, 'mon_calibration_result')) {
            $rules[] = ['fields' => ['mon_calibration_date','mon_calibration_result'], 'mode' => 'set_together'];
        }

        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) continue;
            foreach ($field->validationRules ?? [] as $rule) {
                if (!$rule instanceof IsoCatalogValidationRule) continue;
                if ($rule->rule_type !== self::MUTUAL_EXCLUSIVITY) continue;
                $p = $this->decodePivot($rule);
                $fieldsList = array_values(array_filter(array_map('strval', (array)($p['fields'] ?? []))));
                if (count($fieldsList) < 2) continue;
                $rules[] = ['fields' => $fieldsList, 'mode' => ($p['mode'] ?? 'xor') === 'set_together' ? 'set_together' : 'xor'];
            }
        }

        // Also support `set_together(...)` conditions in `required_condition`.
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField || !$field->required_condition) continue;
            if (preg_match('/set_together\(([a-zA-Z0-9_,]+)\)/', (string)$field->required_condition, $m)) {
                $fieldsList = array_values(array_filter(explode(',', $m[1])));
                $fieldsList[] = $field->technical_key;
                $rules[] = ['fields' => array_values(array_unique($fieldsList)), 'mode' => 'set_together'];
            }
        }

        $seen = [];
        foreach ($rules as $rule) {
            $key = $rule['mode'] . '|' . implode(',', $rule['fields']);
            if (isset($seen[$key])) continue; $seen[$key] = true;
            $present = array_map(fn ($f) => $this->hasValue($data[$f] ?? null), $rule['fields']);
            $count = count(array_filter($present));
            if ($rule['mode'] === 'xor') {
                if ($count !== 1) $this->fail($rule['fields'][0], 'flinkiso.validation.dependency', ['field' => implode('/', $rule['fields']), 'depends_on' => 'exactly one']);
            } else {
                if ($count !== 0 && $count !== count($rule['fields'])) {
                    $this->fail($rule['fields'][0], 'flinkiso.validation.dependency', ['field' => implode('/', $rule['fields']), 'depends_on' => 'all or none']);
                }
            }
        }
    }

    /** Dependency chains with topological order + auto-updates. */
    public function applyDependencyChains(array $data, iterable $fields, ?string $moduleKey = null): array
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $result = ($this->dependencyEngine ?? new DependencyEngine($this->parser ?? new SafeConditionParser(), $this->conditionCache ?? new ConditionCache()))
            ->apply($fields, $data, $moduleKey);
        return $result['data'];
    }

    /** Lazy evaluation: only evaluate rendered fields. */
    public function validateRendered(array $data, iterable $fields, array $renderedKeys, ?string $moduleKey = null, ?int $recordId = null): array
    {
        $rendered = [];
        $keys = array_fill_keys($renderedKeys, true);
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) continue;
            if (isset($keys[$field->technical_key])) $rendered[] = $field;
        }
        return $this->validate($data, $rendered, $moduleKey, $recordId);
    }

    /** Batch validation in one pass + DB transaction. @param array<int,array<string,mixed>> $records */
    public function validateBatch(array $records, iterable $fields, ?string $moduleKey = null): array
    {
        $fields = is_array($fields) ? $fields : iterator_to_array($fields);
        $results = [];
        DB::transaction(function () use ($records, $fields, $moduleKey, &$results): void {
            foreach ($records as $index => $record) {
                try { $results[$index] = $this->validate((array)$record, $fields, $moduleKey, null); }
                catch (ValidationException $e) { $results[$index] = ['__errors' => $e->errors()]; }
            }
        });
        return $results;
    }

    /** Efficient condition-only batch for performance tests. @param array<int,array<string,mixed>> $records @return array<int,bool> */
    public function evaluateBatch(string $expression, array $records, ?string $moduleKey = null): array
    {
        $cache = $this->conditionCache ?? new ConditionCache();
        $parser = $this->parser ?? new SafeConditionParser();
        $ast = $cache->compiled($expression, fn (string $e) => $parser->parse($e));
        $out = [];
        foreach ($records as $i => $record) $out[$i] = $parser->evalNode($ast, (array)$record, $moduleKey);
        return $out;
    }

    /** @param iterable<IsoCatalogField> $fields @return array<int,IsoCatalogField> */
    private function withoutMutualExclusivityRules(iterable $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (!$field instanceof IsoCatalogField) { $out[] = $field; continue; }
            $clone = clone $field;
            $rules = $field->validationRules ?? collect();
            $filtered = collect($rules)->filter(fn ($r) => $r instanceof IsoCatalogValidationRule ? $r->rule_type !== self::MUTUAL_EXCLUSIVITY : true)->values();
            $clone->setRelation('validationRules', $filtered);
            $out[] = $clone;
        }
        return $out;
    }

    private function containsComparison(string $condition): bool
    {
        return (bool)preg_match('/(>=|<=|!=|>|<|(?<![!])=)/', $condition);
    }

    /** @param array<int,IsoCatalogField> $fields */
    private function hasField(array $fields, string $key): bool
    {
        foreach ($fields as $f) if ($f instanceof IsoCatalogField && $f->technical_key === $key) return true;
        return false;
    }

    private function hasValue(mixed $value): bool { return !($value === null || $value === ''); }

    private function fail(string $key, string $messageKey, array $replace = []): void
    {
        throw ValidationException::withMessages([$key => __($messageKey, $replace)]);
    }

    /** @return array<string,mixed> */
    private function decodePivot(IsoCatalogValidationRule $rule): array
    {
        $p = $rule->pivot?->parameters ?? [];
        if (is_string($p)) { $decoded = json_decode($p, true); return is_array($decoded) ? $decoded : []; }
        return (array)$p;
    }

    private function isSimpleM11Expression(string $expression): bool
    {
        // simple `func(args)` no AND/OR/NOT/comparison
        return (bool)preg_match('/^[a-z][a-z0-9_]*\([A-Za-z0-9_., -]*\)$/D', $expression)
            && !preg_match('/\b(AND|OR|NOT|XOR)\b/i', $expression)
            && !preg_match('/(>=|<=|!=|>|<|=|IS\s+NOT\s+NULL|IS\s+NULL)/i', $expression);
    }
}

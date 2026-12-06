<?php

namespace App\Services\FlinkISO\DynamicForm;

use App\Services\IsoCatalog\ValidationEngine;

/**
 * Safe, declarative expression evaluation for VR-013 / VR-012 / VR-021.
 * No eval(), no arbitrary PHP, no nesting/operators/quotes. The grammar is
 * `function_name(comma,separated,tokens)` with an allow-listed function set.
 */
class SafeExpressionEvaluator
{
    public const ALLOWED_FUNCTIONS = ['status_in', 'module_in', 'required_unless_set', 'set_together'];

    public function __construct(private readonly ValidationEngine $engine) {}

    public function evaluate(string $expression, array $data, ?string $moduleKey = null): bool
    {
        return $this->engine->evaluateExpression($expression, $data, $moduleKey);
    }

    public function dateOrderSatisfied(mixed $date, mixed $reference, bool $allowEqual = true): bool
    {
        if (!$this->hasValue($date) || !$this->hasValue($reference)) return true;
        try {
            $a = new \DateTimeImmutable((string) $date);
            $b = new \DateTimeImmutable((string) $reference);
        } catch (\Throwable) { return false; }
        return $allowEqual ? $a >= $b : $a > $b;
    }

    private function hasValue(mixed $value): bool { return !($value === null || $value === ''); }
}

<?php

namespace App\Services\IsoCatalog;

use InvalidArgumentException;

/**
 * Safe recursive-descent parser for FlinkISO condition expressions. No eval.
 */
class SafeConditionParser
{
    private array $tokens = [];
    private int $pos = 0;

    public function parse(string $expression): array
    {
        $expression = trim($expression);
        if ($expression === '') throw new InvalidArgumentException('Empty condition expression.');
        $expression = $this->normalizeImplicitComparisons($expression);
        $this->tokens = $this->tokenize($expression);
        $this->pos = 0;
        $ast = $this->parseOr();
        if ($this->pos < count($this->tokens)) throw new InvalidArgumentException('Unexpected token: ' . $this->tokens[$this->pos]);
        return $ast;
    }

    public function evaluate(string $expression, array $data, ?string $moduleKey = null): bool
    {
        return $this->evalNode($this->parse($expression), $data, $moduleKey);
    }

    public function evalNode(array $node, array $data, ?string $moduleKey = null): bool
    {
        $type = $node['type'] ?? '';
        return match ($type) {
            'or' => $this->evalNode($node['left'], $data, $moduleKey) || $this->evalNode($node['right'], $data, $moduleKey),
            'and' => $this->evalNode($node['left'], $data, $moduleKey) && $this->evalNode($node['right'], $data, $moduleKey),
            'xor' => (bool)$this->evalNode($node['left'], $data, $moduleKey) xor (bool)$this->evalNode($node['right'], $data, $moduleKey),
            'not' => !$this->evalNode($node['expr'], $data, $moduleKey),
            'comparison' => $this->compare($this->operandValue($node['left'], $data, $moduleKey), (string)$node['op'], $this->operandValue($node['right'], $data, $moduleKey)),
            'is_null' => $this->operandValue($node['operand'], $data, $moduleKey) === null,
            'is_not_null' => $this->operandValue($node['operand'], $data, $moduleKey) !== null,
            'function' => $this->evalFunction((string)$node['name'], (array)$node['args'], $data, $moduleKey),
            'atom' => $this->truthy($this->operandValue($node['value'], $data, $moduleKey)),
            default => false,
        };
    }

    public function normalizeImplicitComparisons(string $expression): string
    {
        // `field >= 1 AND <= 25` => `field >= 1 AND field <= 25`.
        return preg_replace_callback(
            '/(AND|OR)\s+(>=|<=|!=|=|>|<)\s*/i',
            function (array $m) use ($expression) {
                $pos = strpos($expression, $m[0]);
                $before = $pos === false ? '' : substr($expression, 0, $pos);
                if (preg_match_all('/([A-Za-z_][A-Za-z0-9_]*)\s*(>=|<=|!=|=|>|<)\s*([^\s()]+)\s*$/i', $before, $mm, PREG_SET_ORDER)) {
                    $last = end($mm);
                    return $m[1] . ' ' . ($last[1] ?? '') . ' ' . $m[2] . ' ';
                }
                return $m[0];
            },
            $expression
        ) ?? $expression;
    }

    /** @return array<int,string> */
    private function tokenize(string $expression): array
    {
        $pattern = '/\s*(\(|\)|,|>=|<=|!=|=|>|<|AND|OR|NOT|XOR|IS|NULL|\'[^\']*\'|"[^"]*"|[^\s(),=!><\']+)\s*/i';
        if (!preg_match_all($pattern, $expression, $matches)) return [];
        $tokens = [];
        foreach ($matches[1] as $token) {
            $t = trim($token);
            if ($t === '') continue;
            $upper = strtoupper($t);
            $tokens[] = in_array($upper, ['AND','OR','NOT','XOR','IS','NULL'], true) ? $upper : $t;
        }
        return $tokens;
    }

    private function parseOr(): array
    {
        $node = $this->parseAnd();
        while ($this->accept('OR') || $this->accept('XOR')) {
            $op = $this->tokens[$this->pos - 1];
            $node = ['type' => $op === 'OR' ? 'or' : 'xor', 'left' => $node, 'right' => $this->parseAnd()];
        }
        return $node;
    }

    private function parseAnd(): array
    {
        $node = $this->parseNot();
        while ($this->accept('AND')) $node = ['type' => 'and', 'left' => $node, 'right' => $this->parseNot()];
        return $node;
    }

    private function parseNot(): array
    {
        if ($this->accept('NOT')) return ['type' => 'not', 'expr' => $this->parseNot()];
        return $this->parseComparison();
    }

    private function parseComparison(): array
    {
        $left = $this->parsePrimary();
        if ($this->accept('IS')) {
            $not = $this->accept('NOT');
            $this->expect('NULL');
            return ['type' => $not ? 'is_not_null' : 'is_null', 'operand' => $left];
        }
        foreach (['>=','<=','!=','=','>','<'] as $op) {
            if ($this->accept($op)) return ['type' => 'comparison', 'left' => $left, 'op' => $op, 'right' => $this->parsePrimary()];
        }
        if (($left['kind'] ?? '') === 'function') return ['type' => 'function', 'name' => $left['name'], 'args' => $left['args']];
        return ['type' => 'atom', 'value' => $left];
    }

    private function parsePrimary(): array
    {
        if ($this->accept('(')) { $node = $this->parseOr(); $this->expect(')'); return $node; }
        if ($this->accept('NULL')) return ['kind' => 'null', 'value' => null];
        $token = $this->tokens[$this->pos] ?? '';
        if ($token === '') throw new InvalidArgumentException('Unexpected end of condition expression.');
        $this->pos++;
        $name = $this->unquote($token);
        if (($this->tokens[$this->pos] ?? '') === '(' && preg_match('/^[a-z][a-z0-9_]*$/i', $name)) {
            $this->pos++;
            $args = [];
            if (($this->tokens[$this->pos] ?? '') !== ')') {
                $args[] = $this->parseOr();
                while ($this->accept(',')) $args[] = $this->parseOr();
            }
            $this->expect(')');
            return ['kind' => 'function', 'name' => strtolower($name), 'args' => $args];
        }
        return ['kind' => $this->literalKind($name), 'value' => $name];
    }

    private function accept(string $token): bool
    {
        if (($this->tokens[$this->pos] ?? '') === $token) { $this->pos++; return true; }
        return false;
    }
    private function expect(string $token): void
    {
        if (!$this->accept($token)) throw new InvalidArgumentException('Expected ' . $token . ', got ' . ($this->tokens[$this->pos] ?? 'EOF'));
    }

    private function operandValue(array $operand, array $data, ?string $moduleKey): mixed
    {
        $kind = $operand['kind'] ?? 'value';
        $value = $operand['value'] ?? null;
        if ($kind === 'null') return null;
        if ($kind === 'number') return (float)$value;
        if ($kind === 'boolean') return $value === true || $value === 'true';
        if ($kind === 'field') {
            $key = (string)$value;
            if (array_key_exists($key, $data)) return $data[$key];
            return $key; // bare token as literal, e.g. high / approved
        }
        return $value;
    }

    private function evalFunction(string $name, array $args, array $data, ?string $moduleKey): bool
    {
        if ($name === 'status_in') {
            $values = array_map(fn ($a) => (string)$this->literal($a), $args);
            return in_array((string)($data['common_status'] ?? ''), $values, true);
        }
        if ($name === 'module_in') {
            $values = array_map(fn ($a) => (string)$this->literal($a), $args);
            return $moduleKey !== null && in_array($moduleKey, $values, true);
        }
        if ($name === 'required_unless_set' && count($args) === 1) return !$this->hasValue($this->fieldValue($data, (string)$this->literal($args[0])));
        if ($name === 'set_together' && count($args) === 1) return $this->hasValue($this->fieldValue($data, (string)$this->literal($args[0])));
        if ($name === 'not_empty' && count($args) === 1) return $this->hasValue($this->fieldValue($data, (string)$this->literal($args[0])));
        if ($name === 'empty' && count($args) === 1) return !$this->hasValue($this->fieldValue($data, (string)$this->literal($args[0])));
        if (str_ends_with($name, '_in') && count($args) >= 1) {
            $field = substr($name, 0, -3);
            $values = array_map(fn ($a) => (string)$this->literal($a), $args);
            return in_array((string)($data[$field] ?? ''), $values, true);
        }
        throw new InvalidArgumentException('Condition function is not allowed by the M11 grammar.');
    }

    private function compare(mixed $a, string $op, mixed $b): bool
    {
        if ($a === null || $b === null) return false;
        if (in_array($op, ['>=','<=','>','<'], true)) {
            if (!is_numeric($a) || !is_numeric($b)) return false;
            return match ($op) { '>=' => (float)$a >= (float)$b, '<=' => (float)$a <= (float)$b, '>' => (float)$a > (float)$b, '<' => (float)$a < (float)$b };
        }
        if (is_numeric($a) && is_numeric($b)) return $op === '=' ? (float)$a === (float)$b : ($op === '!=' ? (float)$a !== (float)$b : false);
        if (is_bool($a) || is_bool($b)) return $op === '=' ? $a === $b : ($op === '!=' ? $a !== $b : false);
        if (!is_string($a) || !is_string($b)) return $op === '!=';
        return $op === '=' ? $a === $b : ($op === '!=' ? $a !== $b : false);
    }

    private function literal(array $node): mixed
    {
        if (($node['type'] ?? '') === 'atom' && is_array($node['value'] ?? null)) return $this->literal($node['value']);
        return $node['value'] ?? null;
    }
    private function fieldValue(array $data, string $key): mixed { return $data[$key] ?? null; }
    private function truthy(mixed $value): bool { return !($value === null || $value === false || $value === '' || $value === '0' || $value === 0); }
    private function hasValue(mixed $value): bool { return !($value === null || $value === ''); }
    private function unquote(string $token): string { return (strlen($token) >= 2 && ($token[0]==="'" || $token[0]==='"') && $token[-1]===$token[0]) ? substr($token,1,-1) : $token; }
    private function literalKind(string $value): string
    {
        if (strtolower($value)==='null') return 'null';
        if (strtolower($value)==='true'||strtolower($value)==='false') return 'boolean';
        if (is_numeric($value)) return 'number';
        return 'field';
    }
}

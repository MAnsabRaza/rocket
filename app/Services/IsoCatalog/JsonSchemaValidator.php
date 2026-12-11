<?php

namespace App\Services\IsoCatalog;

/**
 * JSON Schema 2020-12 validator for the keyword set used by the frozen M11
 * catalog schemas. It intentionally fails closed for unknown schema keywords.
 */
class JsonSchemaValidator
{
    /** @return list<string> */
    public function errors($value, array $schema, string $path = '$'): array
    {
        $errors = [];
        $type = $schema['type'] ?? null;
        if ($type !== null && !$this->matchesType($value, $type)) {
            return ["$path must be of type " . (is_array($type) ? implode('|', $type) : $type)];
        }

        foreach (array_keys($schema) as $keyword) {
            if (!in_array($keyword, [
                '$schema', '$id', 'title', 'description', 'type', 'minItems', 'maxItems', 'items',
                'additionalProperties', 'required', 'properties', 'minLength', 'maxLength', 'pattern',
                'format', 'enum', 'minimum', 'maximum', 'allOf', 'if', 'then', 'const',
            ], true)) {
                $errors[] = "{$path} uses unsupported schema keyword {$keyword}";
            }
        }

        if (isset($schema['enum']) && !$this->containsStrict($schema['enum'], $value)) {
            $errors[] = "{$path} is not one of the permitted values";
        }
        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = "{$path} must equal the declared constant";
        }

        if (is_array($value) && array_is_list($value)) {
            if (isset($schema['minItems']) && count($value) < (int) $schema['minItems']) $errors[] = "{$path} has fewer than {$schema['minItems']} items";
            if (isset($schema['maxItems']) && count($value) > (int) $schema['maxItems']) $errors[] = "{$path} has more than {$schema['maxItems']} items";
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($value as $index => $item) $errors = array_merge($errors, $this->errors($item, $schema['items'], "{$path}[{$index}]"));
            }
        }

        if ($this->isObject($value)) {
            $object = (array) $value;
            foreach ((array) ($schema['required'] ?? []) as $required) {
                if (!array_key_exists($required, $object)) $errors[] = "{$path}.{$required} is required";
            }
            $properties = (array) ($schema['properties'] ?? []);
            foreach ($object as $name => $propertyValue) {
                if (array_key_exists($name, $properties)) {
                    $errors = array_merge($errors, $this->errors($propertyValue, (array) $properties[$name], "{$path}.{$name}"));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = "{$path}.{$name} is not permitted";
                }
            }
        }

        if (is_string($value)) {
            $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
            if (isset($schema['minLength']) && $length < (int) $schema['minLength']) $errors[] = "{$path} is shorter than {$schema['minLength']} characters";
            if (isset($schema['maxLength']) && $length > (int) $schema['maxLength']) $errors[] = "{$path} is longer than {$schema['maxLength']} characters";
            if (isset($schema['pattern']) && @preg_match('~' . str_replace('~', '\\~', (string) $schema['pattern']) . '~u', $value) !== 1) $errors[] = "{$path} does not match its required pattern";
            if (($schema['format'] ?? null) === 'date' && !$this->isIsoDate($value)) $errors[] = "{$path} must be a valid ISO date";
        }

        if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) $errors[] = "{$path} is below the minimum {$schema['minimum']}";
            if (isset($schema['maximum']) && $value > $schema['maximum']) $errors[] = "{$path} is above the maximum {$schema['maximum']}";
        }

        foreach ((array) ($schema['allOf'] ?? []) as $subschema) {
            $errors = array_merge($errors, $this->errors($value, (array) $subschema, $path));
        }
        if (isset($schema['if'], $schema['then']) && $this->errors($value, (array) $schema['if'], $path) === []) {
            $errors = array_merge($errors, $this->errors($value, (array) $schema['then'], $path));
        }

        return array_values(array_unique($errors));
    }

    private function matchesType($value, $type): bool
    {
        foreach ((array) $type as $candidate) {
            $matches = match ($candidate) {
                'array' => is_array($value) && array_is_list($value),
                'object' => $this->isObject($value),
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
                'number' => (is_int($value) || is_float($value)) && is_finite((float) $value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };
            if ($matches) return true;
        }

        return false;
    }

    private function isObject($value): bool
    {
        return is_object($value) || (is_array($value) && (!array_is_list($value) || $value === []));
    }

    private function containsStrict(array $values, $value): bool
    {
        foreach ($values as $candidate) if ($candidate === $value) return true;
        return false;
    }

    private function isIsoDate(string $value): bool
    {
        $date = \DateTime::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }
}

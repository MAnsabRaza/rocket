<?php

namespace App\Services\IsoCatalog;

use DateTime;
use DateTimeInterface;

/**
 * M14.1 mapping engine.
 *
 * Loads the M11 §10.2 default mappings from config/iso_catalog_migration.php,
 * maps legacy field names to the new common_* fields, and validates the mapped
 * record against the new common-field schema. It never writes to a database.
 */
class MigrationMappingEngine
{
    /** @var array<string, mixed> */
    private array $mappings;

    /** @var array<string, array<string, mixed>> */
    private array $targetFields;

    /** @var array<string, array<string, string>> */
    private array $valueMaps;

    public function __construct(?array $mappings = null, ?array $targetFields = null, ?array $valueMaps = null)
    {
        $this->mappings = $mappings ?? (array) config('iso_catalog_migration.mappings', []);
        $this->targetFields = $targetFields ?? (array) config('iso_catalog_migration.target_fields', []);
        $this->valueMaps = $valueMaps ?? (array) config('iso_catalog_migration.value_maps', []);
    }

    /** @return array<string, mixed> */
    public function loadMappings(): array
    {
        return $this->mappings;
    }

    /** @return array<int, string> */
    public function sources(): array
    {
        return array_keys($this->mappings);
    }

    /** @return array<int, string> */
    public function targetKeys(): array
    {
        return array_keys($this->targetFields);
    }

    /** @return array<string, mixed>|null */
    public function mappingFor(string $source): ?array
    {
        return $this->mappings[$source] ?? null;
    }

    /** @return array<int, string> */
    public function targetsFor(string $source): array
    {
        $definition = $this->mappings[$source] ?? [];
        $targets = [];
        foreach ($definition as $key => $target) {
            if (is_int($key)) {
                $targets[] = (string) $target;
            } else {
                $targets[] = (string) $key;
            }
        }

        return array_values(array_unique($targets));
    }

    /**
     * Map a legacy record into the new field names.
     *
     * - numeric mapping entries copy the legacy value into the target field;
     * - string-key mapping entries copy a sibling legacy field into the target;
     * - keys that are already new common_* fields pass through unchanged.
     *
     * @param array<string, mixed> $legacyRecord
     * @return array<string, mixed>
     */
    public function mapRecord(array $legacyRecord): array
    {
        $mapped = [];

        foreach ($this->mappings as $source => $definition) {
            if (!array_key_exists($source, $legacyRecord)) {
                continue;
            }

            $value = $legacyRecord[$source];

            foreach ((array) $definition as $key => $target) {
                if (is_int($key)) {
                    $mapped[$target] = $this->normaliseValue($target, $value);
                    continue;
                }

                // One-to-many mapping: only fill the extra target when the
                // sibling legacy field exists. Never copy an approval state
                // string into an approver or a date field.
                if (array_key_exists($target, $legacyRecord)) {
                    $mapped[$key] = $this->normaliseValue($key, $legacyRecord[$target]);
                }
            }
        }

        foreach ($legacyRecord as $key => $value) {
            if (isset($this->targetFields[$key]) && !array_key_exists($key, $mapped)) {
                $mapped[$key] = $this->normaliseValue($key, $value);
            }
        }

        return $mapped;
    }

    /**
     * @param array<string, mixed> $mappedRecord
     */
    public function validateMapping(array $mappedRecord): bool
    {
        return $this->validateMappingDetailed($mappedRecord) === [];
    }

    /**
     * @param array<string, mixed> $mappedRecord
     * @return array<int, array{field:string, code:string, message:string}>
     */
    public function validateMappingDetailed(array $mappedRecord): array
    {
        $errors = [];

        foreach ($mappedRecord as $field => $value) {
            if (str_starts_with((string) $field, 'common_') && !isset($this->targetFields[$field])) {
                $errors[] = [
                    'field' => (string) $field,
                    'code' => 'unknown_target_field',
                    'message' => "The new schema has no field {$field}.",
                ];
                continue;
            }

            $rule = $this->targetFields[$field] ?? null;
            if ($rule === null) {
                continue;
            }

            if ($value === null || $value === '') {
                if (!empty($rule['required'])) {
                    $errors[] = [
                        'field' => (string) $field,
                        'code' => 'missing_required_value',
                        'message' => "The field {$field} is required.",
                    ];
                }
                continue;
            }

            $type = $rule['type'] ?? 'string';
            if ($type === 'date' && !$this->isValidDate($value)) {
                $errors[] = [
                    'field' => (string) $field,
                    'code' => 'invalid_date',
                    'message' => "The field {$field} must be a valid date, got '{$value}'.",
                ];
                continue;
            }

            if ($type === 'enum' && !in_array((string) $value, $rule['values'] ?? [], true)) {
                $errors[] = [
                    'field' => (string) $field,
                    'code' => 'invalid_status',
                    'message' => "The field {$field} has an unaccepted value '{$value}'.",
                ];
                continue;
            }

            if ($type === 'string') {
                if (!is_scalar($value)) {
                    $errors[] = [
                        'field' => (string) $field,
                        'code' => 'invalid_scalar',
                        'message' => "The field {$field} must be a scalar value.",
                    ];
                    continue;
                }
                $max = (int) ($rule['max'] ?? 0);
                if ($max > 0 && mb_strlen((string) $value) > $max) {
                    $errors[] = [
                        'field' => (string) $field,
                        'code' => 'too_long',
                        'message' => "The field {$field} exceeds {$max} characters.",
                    ];
                }
            }
        }

        return $errors;
    }

    public function normaliseValue(string $target, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $rule = $this->targetFields[$target] ?? [];
        $type = $rule['type'] ?? 'string';

        if (is_string($value)) {
            $value = trim($value);
        }

        if ($type === 'date') {
            return $this->normaliseDate($value);
        }

        if ($type === 'enum') {
            $string = mb_strtolower((string) $value);

            return $this->valueMaps[$target][$string] ?? (string) $value;
        }

        return $value;
    }

    public function normaliseDate(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (!is_string($value) || trim($value) === '') {
            return $value;
        }

        $value = trim($value);
        foreach (['Y-m-d', 'Y/m/d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'Y-m-d H:i:s'] as $format) {
            $date = DateTime::createFromFormat('!' . $format, $value);
            $errors = DateTime::getLastErrors();
            if ($date instanceof DateTime && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->format('Y-m-d');
            }
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('Y-m-d', $timestamp);
    }

    public function isValidDate(mixed $value): bool
    {
        if ($value instanceof DateTimeInterface) {
            return true;
        }
        if (!is_string($value) || trim($value) === '') {
            return false;
        }

        $normalised = $this->normaliseDate($value);
        if (!is_string($normalised)) {
            return false;
        }

        $date = DateTime::createFromFormat('!Y-m-d', $normalised);
        $errors = DateTime::getLastErrors();

        return $date instanceof DateTime
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
    }
}

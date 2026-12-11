<?php

namespace App\Services\IsoCatalog;

use Closure;

/**
 * M12.5 import-boundary validation engine.
 *
 * Kept as a compatibility entry point for import callers. All rule behavior,
 * including organisation timezone resolution, is implemented by the standard
 * ValidationEngine so every input path has identical validation semantics.
 */
class ImportValidationEngine extends ValidationEngine
{
    public function __construct(?Closure $uniqueValueExists = null)
    {
        parent::__construct($uniqueValueExists);
    }

    public function validate(array $data, iterable $fields, ?string $moduleKey = null, ?int $recordId = null): array
    {
        return parent::validate($data, $fields, $moduleKey, $recordId);
    }
}

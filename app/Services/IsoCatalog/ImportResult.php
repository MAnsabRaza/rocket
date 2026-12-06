<?php

namespace App\Services\IsoCatalog;

/** M12.5 import result. No partial silent failures. */
class ImportResult
{
    public function __construct(
        public int $success_count,
        public int $fail_count,
        public ?string $failure_report_path,
        public bool $rejected = false,
        public int $total_rows = 0,
        public string $import_id = '',
        public ?string $error_message = null,
    ) {}
}

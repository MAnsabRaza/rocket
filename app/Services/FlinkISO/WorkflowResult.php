<?php

namespace App\Services\FlinkISO;

use App\Models\FlinkISO\Record;

/** Stable result envelope for workflow actions. */
class WorkflowResult
{
    private function __construct(public bool $success, public string $message, public ?Record $record = null) {}
    public static function success(Record $record, string $message): self { return new self(true, $message, $record); }
    public static function failure(string $message): self { return new self(false, $message); }
}

<?php

namespace App\Services\IsoContent;

class ModuleReport
{
    public int $created   = 0;
    public int $updated   = 0;
    public int $skipped   = 0;
    /** @var string[] technical keys whose active content differs from the defaults */
    public array $conflicts = [];
    /** @var array<int, array{technical_key:string, changed_fields:array, action:string}> */
    public array $conflictDetails = [];
    /** @var string[] customized active rows kept as-is */
    public array $preservedKeys = [];
    /** @var string[] customized active rows replaced after explicit authorization */
    public array $replacedKeys = [];
    /** @var string[] technical keys newly created by this import */
    public array $createdKeys = [];
    /** Exact batch mutation manifest used internally for guarded rollback. */
    public array $mutations = [];

    public function __construct(
        public readonly string $module,
        public readonly int $expected,
        public readonly ?string $batchId = null,
    ) {}

    public function toArray(): array
    {
        return [
            'module'    => $this->module,
            'expected'  => $this->expected,
            'created'   => $this->created,
            'updated'   => $this->updated,
            'skipped'   => $this->skipped,
            'conflicts' => $this->conflicts,
            'conflict_details' => $this->conflictDetails,
            'preserved' => $this->preservedKeys,
            'replaced' => $this->replacedKeys,
        ];
    }
}

<?php

namespace App\Services\IsoCatalog;

use Illuminate\Support\Facades\DB;

/** R5/R4 write-policy enforcement for ordinary edit, import, API. */
class WritePolicyEnforcer
{
    public const SYSTEM_ONLY = [
        'common_created_by', 'common_created_by_id', 'common_created_date',
    ];

    public const WORKFLOW_ONLY = [
        'common_status', 'status',
        'common_approved_by', 'common_approved_by_id', 'common_approval_date',
        'common_reviewed_by', 'common_reviewed_by_id', 'common_review_date',
    ];

    /** `system_only` ignored; `workflow_only` rejected. */
    public function sanitize(array $payload): array
    {
        $payload = $this->assertNoWorkflowOnly($payload);
        foreach (self::SYSTEM_ONLY as $key) unset($payload[$key]);

        if (isset($payload['record_data']) && is_array($payload['record_data'])) {
            $recordData = $this->assertNoWorkflowOnly($payload['record_data']);
            foreach (self::SYSTEM_ONLY as $key) unset($recordData[$key]);
            $payload['record_data'] = $recordData;
        }
        return $payload;
    }

    public function assertNoWorkflowOnly(array $payload): array
    {
        $protected = $this->workflowOnlyKeys();
        foreach ($protected as $key) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null) throw new \DomainException("Write policy: {$key} is workflow_only and must come from WorkflowEngine::transition().");
        }
        return $payload;
    }

    /** @return array<int, string> */
    public function workflowOnlyKeys(): array
    {
        $fromDb = [];
        try {
            if (DB::getSchemaBuilder()->hasTable('iso_catalog_fields')) {
                $fromDb = DB::table('iso_catalog_fields')->where('write_policy', 'workflow_only')->pluck('technical_key')->all();
            }
        } catch (\Throwable) { $fromDb = []; }
        return array_values(array_unique(array_merge(self::WORKFLOW_ONLY, $fromDb, ['common_approved_by_id', 'common_reviewed_by_id', 'common_approved_by', 'common_reviewed_by'])));
    }

    public function isOrdinary(string $fieldKey): bool
    {
        return !in_array($fieldKey, self::SYSTEM_ONLY, true) && !in_array($fieldKey, $this->workflowOnlyKeys(), true);
    }
}

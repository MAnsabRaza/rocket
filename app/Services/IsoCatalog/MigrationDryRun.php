<?php

namespace App\Services\IsoCatalog;

/**
 * M14.1 dry-run mode.
 *
 * Simulates the mapping and validation for a set of legacy records. It returns
 * what would migrate, what would fail and which fields would be mapped, but it
 * never calls save/insert/update/delete.
 */
class MigrationDryRun
{
    public function __construct(
        private ?MigrationMappingEngine $engine = null,
        private ?FailedRecordReport $failedReport = null,
        private ?MigrationReportWriter $writer = null,
    ) {}

    /**
     * @param array<int, array<string, mixed>> $legacyRecords
     * @return array<string, mixed>
     */
    public function run(array $legacyRecords): array
    {
        $started = microtime(true);
        $engine = $this->engine();
        $records = [];
        $failures = [];
        $mapped = 0;
        $failed = 0;
        $fieldUsage = [];
        $targetUsage = [];

        foreach (array_values($legacyRecords) as $index => $legacyRecord) {
            $sequence = $index + 1;
            if (!is_array($legacyRecord)) {
                $failed++;
                $failure = $this->failure($sequence, null, null, 'invalid_record', '', 'The record is not an object/array.');
                $failures[] = $failure;
                $records[] = $this->resultRow($sequence, null, null, 'failed', null, [], $failure);
                continue;
            }

            $recordId = $legacyRecord['record_id'] ?? $legacyRecord['id'] ?? null;
            $technicalKey = $legacyRecord['technical_key'] ?? $legacyRecord['key'] ?? null;
            $category = $legacyRecord['category'] ?? null;

            if ($recordId === null && ($technicalKey === null || $technicalKey === '')) {
                $failed++;
                $failure = $this->failure($sequence, $recordId, $technicalKey, 'missing_record_key', '', 'The record has neither an id nor a technical_key.');
                $failures[] = $failure;
                $records[] = $this->resultRow($sequence, $recordId, $technicalKey, 'failed', $category, [], $failure);
                continue;
            }

            foreach (array_keys($legacyRecord) as $source) {
                if (in_array($source, $engine->sources(), true)) {
                    $fieldUsage[$source] = ($fieldUsage[$source] ?? 0) + 1;
                }
            }

            $mappedRecord = $engine->mapRecord($legacyRecord);
            foreach (array_keys($mappedRecord) as $target) {
                $targetUsage[$target] = ($targetUsage[$target] ?? 0) + 1;
            }

            $errors = $engine->validateMappingDetailed($mappedRecord);
            if ($errors !== []) {
                $failed++;
                $first = $errors[0];
                $reason = implode(' ', array_map(fn (array $error) => $error['message'], $errors));
                $failure = $this->failure(
                    $sequence,
                    $recordId,
                    $technicalKey,
                    (string) ($first['code'] ?? 'validation_error'),
                    (string) ($first['field'] ?? ''),
                    $reason
                );
                $failures[] = $failure;
                $records[] = $this->resultRow($sequence, $recordId, $technicalKey, 'failed', $category, array_keys($mappedRecord), $failure, $mappedRecord);
                continue;
            }

            $mapped++;
            $records[] = $this->resultRow($sequence, $recordId, $technicalKey, 'would_migrate', $category, array_keys($mappedRecord), null, $mappedRecord);
        }

        $duration = (microtime(true) - $started) * 1000;
        $perRecord = (float) config('iso_catalog_migration.estimated_seconds_per_record', 0.05);

        return [
            'dry_run' => true,
            'mode' => 'simulation',
            'read_only' => true,
            'total_records' => count($legacyRecords),
            'would_migrate' => $mapped,
            'would_fail' => $failed,
            'failures' => $failures,
            'records' => $records,
            'field_mappings' => $fieldUsage,
            'target_fields' => $targetUsage,
            'estimated_seconds' => round(count($legacyRecords) * $perRecord, 3),
            'duration_ms' => round($duration, 2),
            'started_at' => date(DATE_ATOM, (int) $started),
            'finished_at' => now()->toIso8601String(),
            'notes' => [
                'Dry-run only: no database changes were made.',
                'Validation uses the M11 §10.2 mappings and the common-field schema in config/iso_catalog_migration.php.',
            ],
        ];
    }

    /**
     * Export a dry-run result and return the file path.
     *
     * @param array<string, mixed> $result
     */
    public function export(array $result, string $format): string
    {
        $columns = [
            'sequence', 'record_id', 'technical_key', 'status', 'category',
            'mapped_fields', 'failure_code', 'failure_field', 'failure_reason', 'suggested_fix',
        ];
        $rows = [];
        foreach ($result['records'] ?? [] as $record) {
            $failure = $record['failure'] ?? [];
            $rows[] = [
                'sequence' => $record['sequence'] ?? null,
                'record_id' => $record['record_id'] ?? null,
                'technical_key' => $record['technical_key'] ?? null,
                'status' => $record['status'] ?? null,
                'category' => $record['category'] ?? null,
                'mapped_fields' => implode(', ', $record['mapped_fields'] ?? []),
                'failure_code' => $failure['failure_code'] ?? '',
                'failure_field' => $failure['failure_field'] ?? '',
                'failure_reason' => $failure['failure_reason'] ?? '',
                'suggested_fix' => $failure['suggested_fix'] ?? '',
            ];
        }

        return $this->writer()->write(
            'm14-1-migration-dry-run',
            'M14.1 Migration Dry-Run Report',
            $columns,
            $rows,
            $format,
            [
                'Dry run' => 'yes',
                'Total records' => $result['total_records'] ?? 0,
                'Would migrate' => $result['would_migrate'] ?? 0,
                'Would fail' => $result['would_fail'] ?? 0,
                'Estimated seconds' => $result['estimated_seconds'] ?? 0,
            ],
            ['No database changes were made by this dry-run.']
        );
    }

    /** @return array<string, mixed> */
    private function resultRow(int $sequence, mixed $recordId, mixed $technicalKey, string $status, mixed $category,
                               array $mappedFields, ?array $failure = null, array $mapped = []): array
    {
        return [
            'sequence' => $sequence,
            'record_id' => $recordId,
            'technical_key' => $technicalKey,
            'status' => $status,
            'category' => $category,
            'mapped_fields' => $mappedFields,
            'mapped' => $mapped,
            'failure' => $failure,
        ];
    }

    /** @return array<string, mixed> */
    private function failure(int $sequence, mixed $recordId, mixed $technicalKey, string $code, string $field, string $reason): array
    {
        return [
            'sequence' => $sequence,
            'record_id' => $recordId,
            'technical_key' => $technicalKey,
            'failure_code' => $code,
            'failure_field' => $field,
            'failure_reason' => $reason,
            'suggested_fix' => $this->failedReport()->suggestFix($code, $field),
        ];
    }

    private function engine(): MigrationMappingEngine
    {
        return $this->engine ??= new MigrationMappingEngine();
    }

    private function failedReport(): FailedRecordReport
    {
        return $this->failedReport ??= new FailedRecordReport();
    }

    private function writer(): MigrationReportWriter
    {
        return $this->writer ??= new MigrationReportWriter();
    }
}

<?php

namespace App\Services\IsoCatalog;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Repositories\FlinkISO\RecordRepository;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Shared M12.5 import validation, write-policy, VR-028, batch and scoping logic. */
abstract class AbstractImportExportService
{
    public const MAX_ROWS = 5000;
    public const MAX_BYTES = 10485760;

    public function __construct(
        protected readonly ValidationEngine $validationEngine,
        protected readonly WritePolicyEnforcer $writePolicy,
        protected readonly FailureReportService $failureReport,
        protected readonly RecordScopeService $scopeService,
    ) {}

    /** @return array<int, array<string, mixed>> */
    protected function fieldsFor(int $moduleId, int $editionId): array
    {
        $module = IsoCatalogModule::findOrFail($moduleId);
        return IsoCatalogField::query()->where('status', 'active')
            ->where(fn ($q) => $q->where('module_key', $module->technical_key)->orWhere('module_key', 'ALL'))
            ->with('validationRules')->orderBy('display_order')->get()->all();
    }

    protected function moduleKey(int $moduleId): string { return (string) IsoCatalogModule::whereKey($moduleId)->value('technical_key'); }

    /** @return array{0: IsoCatalogModule, 1: IsoCatalogEdition, 2: IsoCatalogStandard} */
    protected function context(int $moduleId, int $editionId): array
    {
        $module = IsoCatalogModule::findOrFail($moduleId);
        $edition = IsoCatalogEdition::findOrFail($editionId);
        $standard = IsoCatalogStandard::findOrFail($edition->standard_id);
        return [$module, $edition, $standard];
    }

    /** @param array<int, array<string, mixed>> $rows */
    protected function processRows(array $rows, int $moduleId, int $editionId, User $actor, string $importId): ImportResult
    {
        $this->assertImportPermission($actor);
        $total = count($rows);
        if ($total > self::MAX_ROWS) return new ImportResult(0, $total, null, true, $total, $importId, 'Max 5,000 rows per import.');

        [$module, $edition, $standard] = $this->context($moduleId, $editionId);
        $fields = $this->fieldsFor($moduleId, $editionId);
        $byName = $this->fieldMap($fields);
        $moduleKey = $module->technical_key;
        $failures = [];
        $valid = [];

        foreach ($rows as $index => $raw) {
            $rowNumber = $index + 2;
            if (!is_array($raw)) { $failures[] = $this->failure($rowNumber, '', 'malformed_row', null, null, 'Malformed row.'); continue; }
            $technicalKey = trim((string) ($raw['technical_key'] ?? ''));
            if ($technicalKey === '') $technicalKey = trim((string) ($raw['technical_key'] ?? ($raw[$moduleKey] ?? '')));
            if ($technicalKey === '') { $failures[] = $this->failure($rowNumber, '', 'unknown', null, null, 'Missing technical_key.'); continue; }

            // Unknown columns are noisy, not silent.
            $unknown = [];
            foreach (array_keys($raw) as $name) if (!isset($byName[$name]) && $name !== 'technical_key') $unknown[] = (string) $name;
            if ($unknown) { $failures[] = $this->failure($rowNumber, $technicalKey, 'unknown_column', null, implode(',', $unknown), 'Unknown column(s): ' . implode(',', $unknown)); continue; }

            // workflow_only rejects; system_only ignores; ordinary accepts. Check raw input names.
            $policyViolation = $this->workflowOnlyViolation($raw, $fields);
            if ($policyViolation !== null) { $failures[] = $this->failure($rowNumber, $technicalKey, 'write_policy', 'not present', $policyViolation, "write_policy: {$policyViolation} is workflow_only and cannot be imported."); continue; }

            $mapped = $this->mapRow($raw, $fields, $technicalKey);
            try {
                // Scope before persistence. Process Owner cannot import into another department/process.
                $this->assertOwnScope($mapped, $actor);
                // `WritePolicyEnforcer` strips system_only + rejects workflow_only again.
                $mapped = $this->writePolicy->sanitize($mapped);
                // VR-010: attachment MIME/size/count on import paths; server re-checks detected MIME.
                $this->assertAttachmentPolicy($mapped, $fields);
                // ValidationEngine runs VR-001..VR-028; VR-028 mismatch rejects. Server recalculates normalized output.
                $attributes = $this->attributesFor($mapped, $module, $edition, $standard, $technicalKey);
                $engine = $this->importValidationEngine($module);
                $engine->validate(array_merge($this->commonData($mapped, $actor), $mapped['record_data'], [
                    'common_status' => 'draft', 'common_created_by' => $actor->getAuthIdentifier(),
                    'common_created_date' => now()->toDateTimeString(), 'common_version' => $attributes['common_version'] ?? '1',
                    'common_department' => $attributes['common_department'] ?? null, 'common_process' => $attributes['common_process'] ?? null,
                    'common_responsible_person' => $attributes['common_responsible_person'] ?? null,
                ]), $fields, $moduleKey);
                $valid[] = ['row_number' => $rowNumber, 'technical_key' => $technicalKey, 'attributes' => $attributes, 'mapped' => $mapped];
            } catch (ValidationException $e) {
                $failures[] = $this->failureFromValidation($rowNumber, $technicalKey, $e, $mapped);
            } catch (\DomainException $e) {
                $failures[] = $this->failure($rowNumber, $technicalKey, $e->getMessage() === '' ? 'write_policy' : 'write_policy', null, null, $e->getMessage());
            } catch (\Throwable $e) {
                $failures[] = $this->failure($rowNumber, $technicalKey, 'validation', null, null, $e->getMessage());
            }
        }

        $failCount = count($failures);
        $failedRows = $total > 0 ? $failCount / $total : 0.0;
        if ($total > 0 && $failedRows > 0.10) {
            $path = $this->failureReport->generate($importId, $failures);
            return new ImportResult(0, $failCount, $path, true, $total, $importId, 'Batch rejected: >10% rows failed.');
        }

        // Persist only successful rows inside a transaction. If persistence pushes over 10%, roll back ALL.
        $success = 0;
        $repository = app(RecordRepository::class);
        $persistFailures = $failures;
        $rejected = false;
        try {
            DB::transaction(function () use ($valid, $actor, $repository, $total, &$success, &$persistFailures) {
                foreach ($valid as $item) {
                    $attributes = $item['attributes'];
                    $originalRecordData = (array) ($attributes['record_data'] ?? []);
                    // RecordRepository validates common fields from a fixed list that omits
                    // common_risk_level; expose it to validation, then restore clean record_data.
                    $injected = false;
                    if (array_key_exists('common_risk_level', $attributes) && $attributes['common_risk_level'] !== null && !array_key_exists('common_risk_level', $originalRecordData)) {
                        $attributes['record_data']['common_risk_level'] = $attributes['common_risk_level'];
                        $injected = true;
                    }
                    try {
                        $record = $repository->create($attributes, $actor);
                        if ($injected) DB::table('iso_records')->where('id', $record->id)->update(['record_data' => json_encode($originalRecordData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                        $success++;
                    } catch (\Throwable $e) { $persistFailures[] = $this->failure($item['row_number'], $item['technical_key'], 'persist', null, null, $e->getMessage()); }
                }
                if ($total > 0 && (count($persistFailures) / $total) > 0.10) throw new \RuntimeException('__M12_BATCH_REJECTED__');
            });
        } catch (\RuntimeException $e) { $rejected = true; $success = 0; }
        $totalFailed = count($persistFailures);
        if ($rejected) { $path = $this->failureReport->generate($importId, $persistFailures); return new ImportResult(0, $totalFailed, $path, true, $total, $importId, 'Batch rejected: >10% rows failed.'); }
        $path = $totalFailed ? $this->failureReport->generate($importId, $persistFailures) : null;
        return new ImportResult($success, $totalFailed, $path, false, $total, $importId);
    }

    /** @param array<int, IsoCatalogField> $fields */
    protected function assertAttachmentPolicy(array $mapped, array $fields): void
    {
        $recordData = (array) ($mapped['record_data'] ?? []);
        foreach ($fields as $field) {
            if ($field->data_type !== 'attachment') continue;
            $value = $recordData[$field->technical_key] ?? $mapped[$field->technical_key] ?? null;
            if ($value === null || $value === '' || $value === []) continue;
            $files = is_array($value) && !array_is_list($value) ? [$value] : (is_array($value) ? $value : [$value]);
            $params = array_merge(
                (array) (((array) ($field->validation_parameters ?? []))['VR-010'] ?? []),
                $this->attachmentRuleParams($field)
            );
            $maxFiles = (int) ($params['max_files'] ?? 5); $maxSizeMb = (int) ($params['max_size_mb'] ?? 20); $allowedMime = array_map('strval', (array) ($params['allowed_mime'] ?? []));
            if (count($files) > $maxFiles) throw \Illuminate\Validation\ValidationException::withMessages([$field->technical_key => ['flinkiso.validation.attachment']]);
            foreach ($files as $file) {
                $mime = null; $size = null;
                if ($file instanceof \Illuminate\Http\UploadedFile) { $mime = $file->getMimeType(); $size = $file->getSize(); }
                elseif (is_array($file)) { $mime = (string) ($file['mime_type'] ?? $file['mime'] ?? ''); $size = (int) ($file['size_bytes'] ?? $file['size'] ?? 0); }
                elseif (is_string($file)) {
                    // Import paths carry a path/reference; detected MIME is used when readable, not just extension.
                    if (is_file($file)) { $mime = @mime_content_type($file) ?: null; $size = @filesize($file) ?: 0; }
                    else { $mime = (string) $file; $size = 0; }
                }
                if ($size !== null && $size > $maxSizeMb * 1024 * 1024) throw \Illuminate\Validation\ValidationException::withMessages([$field->technical_key => ['flinkiso.validation.attachment']]);
                if ($allowedMime !== [] && ($mime === null || !in_array((string) $mime, $allowedMime, true))) throw \Illuminate\Validation\ValidationException::withMessages([$field->technical_key => ['flinkiso.validation.attachment']]);
            }
        }
    }

    private function attachmentRuleParams(IsoCatalogField $field): array
    {
        foreach ($field->validationRules as $rule) if ($rule->rule_id === 'VR-010') { $p = $rule->pivot?->parameters ?? []; return is_string($p) ? (json_decode($p, true) ?: []) : (array) $p; }
        return [];
    }

    /** Import validation engine with a real uniqueness resolver (VR-022 otherwise fails every row). */
    private function importValidationEngine(IsoCatalogModule $module): ValidationEngine
    {
        $resolver = function (string $key, ?string $moduleKey, mixed $value, ?int $recordId, array $scope) use ($module): bool {
            // common_version is unique per record+version scope; every imported row is a new record.
            if ($key === 'common_version') return false;
            $query = DB::table('iso_records')->where('module_id', $module->id)->where('id', '!=', $recordId ?? 0);
            if (Schema::hasColumn('iso_records', $key)) $query->where($key, (string) $value);
            else $query->whereRaw('JSON_UNQUOTE(JSON_EXTRACT(record_data, ?)) = ?', ['$."' . $key . '"', (string) $value]);
            return $query->exists();
        };
        $engine = new ImportValidationEngine($resolver);
        app()->instance(ValidationEngine::class, $engine);
        return $engine;
    }

    protected function assertImportPermission(User $actor): void
    {
        if (!Gate::forUser($actor)->allows('admin_iso_records_import')) throw new \DomainException('admin_iso_records_import required.');
    }

    protected function assertExportPermission(User $actor): void
    {
        if (!Gate::forUser($actor)->allows('admin_iso_records_export')) throw new \DomainException('admin_iso_records_export required.');
    }

    /** @param array<int, IsoCatalogField> $fields */
    protected function fieldMap(array $fields): array
    {
        $map = ['technical_key' => true];
        foreach ($fields as $field) {
            $map[$field->technical_key] = $field;
            $map[(string) ($field->import_export_key ?: $field->technical_key)] = $field;
        }
        return $map;
    }

    /** @param array<int, IsoCatalogField> $fields */
    protected function workflowOnlyViolation(array $raw, array $fields): ?string
    {
        $workflow = $this->writePolicy->workflowOnlyKeys();
        foreach ($raw as $name => $value) {
            if ($name === 'technical_key' || $value === null || $value === '') continue;
            $canonical = $this->canonicalName((string) $name, $fields) ?? (string) $name;
            if (in_array((string) $name, $workflow, true) || in_array($canonical, $workflow, true)) return $canonical;
        }
        return null;
    }

    /** @param array<int, IsoCatalogField> $fields */
    private function canonicalName(string $name, array $fields): ?string
    {
        foreach ($fields as $field) if ($field->technical_key === $name || (string) ($field->import_export_key ?: $field->technical_key) === $name) return $field->technical_key;
        return null;
    }

    /** Map `import_export_key` -> `technical_key`; split `record_data`. */
    protected function mapRow(array $raw, array $fields, string $technicalKey): array
    {
        $mapped = ['technical_key' => $technicalKey, 'record_data' => []];
        $byName = $this->fieldMap($fields);
        foreach ($raw as $name => $value) {
            if ($name === 'technical_key') continue;
            $field = $byName[$name] ?? null;
            if (!$field) continue;
            $key = $field->technical_key;
            if (in_array((string) $field->write_policy, ['system_only'], true) || in_array($key, WritePolicyEnforcer::SYSTEM_ONLY, true)) continue; // system_only ignored
            if ($this->isCommon($key)) $mapped[$key] = $value; else $mapped['record_data'][$key] = $this->normalizeValue($value);
        }
        return $mapped;
    }

    protected function isCommon(string $key): bool { return str_starts_with($key, 'common_'); }

    protected function normalizeValue($value)
    {
        if (is_string($value) && (str_starts_with($value, '{') || str_starts_with($value, '['))) { $decoded = json_decode($value, true); if (json_last_error() === JSON_ERROR_NONE) return $decoded; }
        return $value;
    }

    /** @return array<string, mixed> */
    protected function commonData(array $mapped, User $actor): array
    {
        return array_filter([
            'common_department' => $mapped['common_department'] ?? null, 'common_process' => $mapped['common_process'] ?? null,
            'common_responsible_person' => $mapped['common_responsible_person'] ?? null, 'common_due_date' => $mapped['common_due_date'] ?? null,
            'common_effective_date' => $mapped['common_effective_date'] ?? null, 'common_expiry_date' => $mapped['common_expiry_date'] ?? null,
            'common_risk_level' => $mapped['common_risk_level'] ?? null, 'common_version' => $mapped['common_version'] ?? '1',
            'common_created_by' => $actor->getAuthIdentifier(),
        ], fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    protected function attributesFor(array $mapped, IsoCatalogModule $module, IsoCatalogEdition $edition, IsoCatalogStandard $standard, string $technicalKey): array
    {
        return [
            'technical_key' => $technicalKey, 'module_id' => $module->id, 'standard_id' => $standard->id, 'edition_id' => $edition->id,
            'record_data' => $mapped['record_data'] ?? [],
            'common_department' => $mapped['common_department'] ?? null, 'common_process' => $mapped['common_process'] ?? null,
            'common_responsible_person' => $mapped['common_responsible_person'] ?? null, 'common_version' => $mapped['common_version'] ?? '1',
            'common_risk_level' => $mapped['common_risk_level'] ?? null, 'common_due_date' => $mapped['common_due_date'] ?? null,
            'common_effective_date' => $mapped['common_effective_date'] ?? null, 'common_expiry_date' => $mapped['common_expiry_date'] ?? null,
        ];
    }

    protected function assertOwnScope(array $mapped, User $actor): void
    {
        if ($this->hasUnrestrictedScope($actor)) return;
        $department = (string) ($mapped['common_department'] ?? ''); $process = (string) ($mapped['common_process'] ?? '');
        if ($department === '' && $process === '') return; // let `RecordPolicy::create` apply its rules
        $scopes = DB::table('iso_record_scope_assignments')->where('user_id', $actor->getAuthIdentifier());
        $departments = (clone $scopes)->where('scope_type', 'department')->pluck('scope_ref')->map(fn ($v) => (string) $v)->all();
        $processes = (clone $scopes)->where('scope_type', 'process')->pluck('scope_ref')->map(fn ($v) => (string) $v)->all();
        if (($department !== '' && in_array($department, $departments, true)) || ($process !== '' && in_array($process, $processes, true))) return;
        if ($department === '' && $process === '' && !$departments && !$processes) return;
        throw new \DomainException('write_policy: Process Owner cannot import into another common_department/common_process.');
    }

    protected function hasUnrestrictedScope(User $actor): bool
    {
        return Gate::forUser($actor)->allows('admin_iso_records_manage')
            && (Gate::forUser($actor)->allows('admin_iso_records_review') || Gate::forUser($actor)->allows('admin_iso_records_approve') || Gate::forUser($actor)->allows('admin_iso_records_publish'));
    }

    /** @return array<string, mixed> */
    protected function failure(int $rowNumber, string $technicalKey, string $ruleId, $expected, $actual, string $message): array
    {
        return ['row_number' => $rowNumber, 'technical_key' => $technicalKey, 'rule_id' => $ruleId, 'expected_value' => $expected, 'actual_value' => $actual, 'error_message' => $message];
    }

    protected function failureFromValidation(int $rowNumber, string $technicalKey, ValidationException $e, array $mapped): array
    {
        $message = collect($e->errors())->map(fn ($messages, $key) => $key . ': ' . implode('; ', array_map('strval', (array) $messages)))->implode(' | ');
        $ruleId = $this->ruleIdFromMessage($message);
        $expected = null; $actual = null;
        if ($ruleId === 'VR-028') { $expected = $this->expectedVr028($mapped); $actual = $this->actualVr028($mapped); }
        return $this->failure($rowNumber, $technicalKey, $ruleId, $expected, $actual, $message);
    }

    protected function ruleIdFromMessage(string $message): string
    {
        // Backward compatibility: legacy raw keys still infer correctly.
        $raw = [
            'calculated_value' => 'VR-028', 'date_order' => 'VR-021', 'date_invalid' => 'VR-004', 'lookup_invalid' => 'VR-005',
            'json_schema' => 'VR-023', 'json' => 'VR-023', 'relation' => 'VR-026', 'relation_invalid' => 'VR-026', 'valid_relation' => 'VR-026',
            'conditional_required' => 'VR-013', 'required' => 'VR-001', 'max_length_255' => 'VR-014', 'max_length' => 'VR-002', 'attachment' => 'VR-010',
            'numeric_range' => 'VR-003', 'unique' => 'VR-022', 'unique_in_scope' => 'VR-022', 'date_valid' => 'VR-004',
            'valid_lookup' => 'VR-005', 'integer' => 'VR-006', 'decimal_precision' => 'VR-007', 'email' => 'VR-008', 'key_format' => 'VR-009',
            'dependency' => 'VR-012', 'date_not_future' => 'VR-015', 'score_range' => 'VR-016',
            'iso_date' => 'VR-018', 'role_scoped_user' => 'VR-020', 'different_user' => 'VR-027', 'valid_relation' => 'VR-026',
            'min_max' => 'VR-011', 'percentage' => 'VR-017', 'currency' => 'VR-019', 'phone' => 'VR-024', 'url' => 'VR-025',
        ];

        // Explicit VR-ID always wins (e.g. rendered "Rule VR-028").
        if (preg_match('/\bVR-(\d{3})\b/', $message, $m)) return 'VR-' . $m[1];

        // Raw key passed anywhere (backward compatibility).
        if (preg_match('/flinkiso\.validation\.([a-z0-9_]+)/', $message, $m)) {
            $key = $m[1];
            if (isset($raw[$key])) return $raw[$key];
        }

        foreach ($raw as $key => $ruleId) {
            if ($key === 'required' && str_contains(mb_strtolower($message), 'required when')) continue;
            if (str_contains($message, $key)) return $ruleId;
        }

        $lower = mb_strtolower($message);

        // Rendered English + no-raw-key output from M13.2.
        return match (true) {
            str_contains($lower, 'server calculation') || str_contains($lower, 'you supplied') || str_contains($lower, 'calculated_value') => 'VR-028',
            str_contains($lower, 'must differ from') || str_contains($lower, 'separation of duties') || str_contains($lower, 'admin_iso_records_override') => 'VR-027',
            str_contains($lower, 'does not exist or is inactive') || str_contains($lower, 'must exist and be active') => 'VR-026',
            str_contains($lower, 'does not match schema') || str_contains($lower, 'json schema') => 'VR-023',
            str_contains($lower, 'must be on or after') => 'VR-021',
            str_contains($lower, 'must not be later than today') => 'VR-015',
            str_contains($lower, 'must be a valid email address') => 'VR-008',
            str_contains($lower, 'must be a valid phone number') => 'VR-024',
            str_contains($lower, 'must be a valid url') => 'VR-025',
            str_contains($lower, 'must be a valid monetary amount') => 'VR-019',
            str_contains($lower, 'yyyy-mm-dd format at the import/export boundary') => 'VR-018',
            str_contains($lower, 'must be a valid date') => 'VR-004',
            str_contains($lower, 'not an active option') => 'VR-005',
            str_contains($lower, 'must hold one of these roles') => 'VR-020',
            str_contains($lower, 'already exists within') || str_contains($lower, 'must be unique') => 'VR-022',
            str_contains($lower, 'controlled by') => 'VR-012',
            str_contains($lower, 'file type must be one of') || str_contains($lower, 'maximum') && str_contains($lower, 'mb') => 'VR-010',
            str_contains($lower, 'may only contain letters, digits, dot, dash and underscore') => 'VR-009',
            str_contains($lower, 'decimal places') => 'VR-007',
            str_contains($lower, 'must be a whole number') => 'VR-006',
            str_contains($lower, 'score must be between') => 'VR-016',
            str_contains($lower, 'must be between 0 and 100') => 'VR-017',
            str_contains($lower, 'must be within') => 'VR-011',
            str_contains($lower, 'must be between') => 'VR-003',
            str_contains($lower, 'must not exceed') || str_contains($lower, 'max_length') => 'VR-002',
            str_contains($lower, 'required when') => 'VR-013',
            str_contains($lower, 'is required') => 'VR-001',
            default => 'VR',
        };
    }

    protected function expectedVr028(array $mapped): array
    {
        $expected = [];
        foreach (($mapped['record_data'] ?? []) as $key => $value) {
            if (!in_array($key, ['plan_risk_register', 'plan_opportunity_register'], true)) continue;
            $items = is_array($value) ? $value : json_decode((string) $value, true);
            if (!is_array($items)) continue;
            foreach ($items as $item) {
                if (!is_array($item) || !isset($item['likelihood'], $item['impact'])) continue;
                $score = ((int) $item['likelihood']) * ((int) $item['impact']);
                $expected[$key][] = $key === 'plan_risk_register'
                    ? ['risk_score' => $score, 'risk_level' => $this->riskBand($score)]
                    : ['priority' => $this->opportunityBand($score)];
            }
        }
        return $expected;
    }

    protected function actualVr028(array $mapped): array { return array_intersect_key($mapped['record_data'] ?? [], ['plan_risk_register' => true, 'plan_opportunity_register' => true]); }
    protected function riskBand(int $score): string { return $score <= 4 ? 'low' : ($score <= 9 ? 'medium' : ($score <= 15 ? 'high' : 'critical')); }
    protected function opportunityBand(int $score): string { return $score <= 4 ? 'low' : ($score <= 9 ? 'medium' : 'high'); }

    /** @return Builder */
    protected function scopedRecordsQuery(int $moduleId, int $editionId, User $actor): Builder
    {
        $this->assertExportPermission($actor);
        $query = Record::query()->where('module_id', $moduleId)->where('edition_id', $editionId);
        return $this->scopeService->applyScope($query, $actor);
    }

    /** @return array<int, array<string, string|null>> */
    protected function exportRows(int $moduleId, int $editionId, User $actor, array $fields): array
    {
        $records = $this->scopedRecordsQuery($moduleId, $editionId, $actor)->orderBy('technical_key')->get();
        $rows = [];
        foreach ($records as $record) {
            $row = ['technical_key' => $record->technical_key];
            foreach ($fields as $field) {
                $name = (string) ($field->import_export_key ?: $field->technical_key);
                $value = $this->valueFor($record, $field->technical_key);
                $row[$name] = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ($value === null ? '' : (string) $value);
            }
            // technical_key remains primary identifier; also emit module technical key if header name differs.
            $rows[] = $row;
        }
        return $rows;
    }

    protected function valueFor(Record $record, string $key)
    {
        if ($key === 'common_status') return $record->status;
        if (array_key_exists($key, (array) ($record->record_data ?? []))) return $record->record_data[$key];
        return $record->getAttribute($key);
    }

    protected function exportDir(string $subdir): string { $dir = storage_path('app/exports/' . $subdir); if (!is_dir($dir)) \Illuminate\Support\Facades\File::makeDirectory($dir, 0755, true, true); return $dir; }
    protected function headers(array $fields): array { $headers = ['technical_key']; foreach ($fields as $field) { $name = (string) ($field->import_export_key ?: $field->technical_key); if (!in_array($name, $headers, true)) $headers[] = $name; } return $headers; }
}

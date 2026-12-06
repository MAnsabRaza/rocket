<?php

namespace App\Services\IsoCatalog;

use App\Models\FlinkISO\RecordVersion;
use App\Models\FlinkISO\IsoAuditLog;
use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogField;
use App\Models\IsoRecord;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * M12.4 workflow state machine.
 *
 * Seven states only. Any invalid transition throws DomainException. Permissions
 * are Laravel Gates; no role name is hardcoded. Every transition re-verifies
 * VR-028, creates an immutable published snapshot, and writes `iso_audit_log`.
 */
class WorkflowEngine
{
    public const STATE_DRAFT = 'draft';
    public const STATE_SUBMITTED = 'submitted';
    public const STATE_REVIEWED = 'reviewed';
    public const STATE_APPROVED = 'approved';
    public const STATE_PUBLISHED = 'published';
    public const STATE_ARCHIVED = 'archived';
    public const STATE_RETURNED = 'returned';

    public const STATES = [
        self::STATE_DRAFT, self::STATE_SUBMITTED, self::STATE_REVIEWED, self::STATE_APPROVED,
        self::STATE_PUBLISHED, self::STATE_ARCHIVED, self::STATE_RETURNED,
    ];

    /** @var array<string, array<int, string>> */
    public const VALID_TRANSITIONS = [
        self::STATE_DRAFT => [self::STATE_SUBMITTED],
        self::STATE_SUBMITTED => [self::STATE_REVIEWED, self::STATE_RETURNED],
        self::STATE_REVIEWED => [self::STATE_APPROVED, self::STATE_RETURNED],
        self::STATE_APPROVED => [self::STATE_PUBLISHED, self::STATE_RETURNED],
        self::STATE_PUBLISHED => [self::STATE_ARCHIVED],
        self::STATE_ARCHIVED => [],
        self::STATE_RETURNED => [self::STATE_DRAFT],
    ];

    /** @var array<string, string> */
    public const TRANSITION_PERMISSIONS = [
        self::STATE_DRAFT . '->' . self::STATE_SUBMITTED => 'admin_iso_records_submit',
        self::STATE_SUBMITTED . '->' . self::STATE_REVIEWED => 'admin_iso_records_review',
        self::STATE_REVIEWED . '->' . self::STATE_APPROVED => 'admin_iso_records_approve',
        self::STATE_APPROVED . '->' . self::STATE_PUBLISHED => 'admin_iso_records_publish',
        self::STATE_PUBLISHED . '->' . self::STATE_ARCHIVED => 'admin_iso_records_publish',
        self::STATE_SUBMITTED . '->' . self::STATE_RETURNED => 'admin_iso_records_review',
        self::STATE_REVIEWED . '->' . self::STATE_RETURNED => 'admin_iso_records_approve',
        self::STATE_APPROVED . '->' . self::STATE_RETURNED => 'admin_iso_records_approve',
        self::STATE_RETURNED . '->' . self::STATE_DRAFT => 'admin_iso_records_manage',
    ];

    /** Returned permission alternatives from M11 §9.5. */
    public const RETURN_PERMISSIONS = ['admin_iso_records_review', 'admin_iso_records_approve'];

    public function __construct(private readonly ValidationEngine $validation) {}

    public function canTransition(IsoRecord|Record $record, string $targetState, User $actor, ?string $overrideReason = null): bool
    {
        $from = $this->state($record);
        if (!in_array($targetState, self::STATES, true)) return false;
        if (!in_array($targetState, self::VALID_TRANSITIONS[$from] ?? [], true)) return false;

        $key = $from . '->' . $targetState;
        if ($key === self::STATE_SUBMITTED . '->' . self::STATE_RETURNED || $key === self::STATE_REVIEWED . '->' . self::STATE_RETURNED || $key === self::STATE_APPROVED . '->' . self::STATE_RETURNED) {
            if (!Gate::forUser($actor)->allows('admin_iso_records_review') && !Gate::forUser($actor)->allows('admin_iso_records_approve')) return false;
        } else {
            $permission = self::TRANSITION_PERMISSIONS[$key] ?? null;
            if ($permission !== null && !Gate::forUser($actor)->allows($permission)) return false;
        }

        // Published/archived cannot be returned.
        if (in_array($from, [self::STATE_PUBLISHED, self::STATE_ARCHIVED], true) && $targetState === self::STATE_RETURNED) return false;
        return true;
    }

    public function transition(IsoRecord|Record $record, string $targetState, User $actor, ?string $comment = null, ?string $overrideReason = null): IsoRecord|Record
    {
        $from = $this->state($record);
        if (!in_array($targetState, self::STATES, true)) throw new \DomainException("M12.4: Unknown workflow state '{$targetState}'.");
        if (!in_array($targetState, self::VALID_TRANSITIONS[$from] ?? [], true)) throw new \DomainException("M12.4: Invalid transition {$from} -> {$targetState}.");
        if (!$this->canTransition($record, $targetState, $actor, $overrideReason)) throw new \DomainException("M12.4: Permission denied for {$from} -> {$targetState}.");

        // VR-027 separation of duties for approval.
        if ($targetState === self::STATE_APPROVED) {
            $creator = (int) ($record->common_created_by ?? $record->common_created_by_id ?? 0);
            $approver = (int) $actor->getAuthIdentifier();
            if ($creator === $approver) {
                if (!Gate::forUser($actor)->allows('admin_iso_records_override')) {
                    throw new \DomainException('VR-027: Approver must differ from creator');
                }
                if ($overrideReason === null || trim($overrideReason) === '' || strlen(trim($overrideReason)) < 10) {
                    throw new \DomainException('VR-027: Override requires admin_iso_records_override + reason >= 10 chars');
                }
                // Admin-only override + reason + audit; not ordinary edit/import/API.
            }
        }

        // VR-028 re-verification on EVERY transition before saving.
        $this->reverifyCalculatedValues($record);

        return DB::transaction(function () use ($record, $targetState, $actor, $comment, $overrideReason, $from) {
            $locked = $this->reloadForUpdate($record);
            // Re-check under lock.
            if ($this->state($locked) !== $from) throw new \DomainException('M12.4: Record state changed concurrently.');
            $this->reverifyCalculatedValues($locked);

            $before = ['status' => $from, 'common_status' => $from];
            $now = now();
            $updates = ['status' => $targetState, 'common_status' => $targetState, 'updated_at' => $now];

            if ($targetState === self::STATE_REVIEWED) {
                // iso_records has common_reviewed_by_id, not common_reviewed_by.
                $updates['common_reviewed_by_id'] = $actor->getAuthIdentifier();
                $updates['common_review_date'] = $now->toDateString();
            }
            if ($targetState === self::STATE_APPROVED) {
                $creator = (int) ($locked->common_created_by ?? $locked->common_created_by_id ?? 0);
                $approver = (int) $actor->getAuthIdentifier();
                $isOverride = $creator === $approver;
                // Re-check under lock.
                if ($isOverride) {
                    if (!Gate::forUser($actor)->allows('admin_iso_records_override') || trim((string) $overrideReason) === '' || strlen(trim((string) $overrideReason)) < 10) {
                        throw new \DomainException('VR-027: Approver must differ from creator or use admin_iso_records_override + reason >= 10 chars');
                    }
                }
                $updates['common_approved_by'] = $actor->getAuthIdentifier();
                $updates['common_approved_by_id'] = $actor->getAuthIdentifier();
                $updates['common_approval_date'] = $now->toDateString();
            }
            if ($targetState === self::STATE_DRAFT) {
                // returned -> draft via edit; clear workflow fields only.
                $updates['common_approval_date'] = null; $updates['common_approved_by'] = null; $updates['common_approved_by_id'] = null;
            }
            if ($targetState === self::STATE_ARCHIVED) $updates['archived_at'] = $now;

            // Server-owned system fields are never trusted from input.
            unset($updates['common_created_by'], $updates['common_created_by_id'], $updates['common_created_date']);

            // Use query builder inside the workflow so published -> archived is allowed by the engine,
            // while model-level guards block ordinary user updates.
            DB::table('iso_records')->where('id', $locked->id)->update($updates);
            $locked->refresh();

            if ($targetState === self::STATE_PUBLISHED) {
                $versionId = $this->createPublishedSnapshot($locked, $actor);
                DB::table('iso_records')->where('id', $locked->id)->update([
                    'published_snapshot_id' => $versionId,
                    'published_version_id' => $versionId,
                    'current_version_id' => $versionId,
                    'updated_at' => now(),
                ]);
                $locked->refresh();
            }

            $after = $locked->toArray();
            $after['status'] = $targetState; $after['common_status'] = $targetState;
            $this->writeAudit($locked, $actor, $targetState, $before, $after, $comment, $overrideReason);
            return $locked->fresh() ?? $locked;
        });
    }

    /** @return array<int, string> */
    public function getAvailableTransitions(IsoRecord|Record $record, User $actor): array
    {
        $from = $this->state($record);
        return array_values(array_filter(self::VALID_TRANSITIONS[$from] ?? [], fn ($target) => $this->canTransition($record, $target, $actor)));
    }

    public function state(IsoRecord|Record $record): string { return (string) ($record->status ?: $record->common_status ?: self::STATE_DRAFT); }

    /** VR-028: block transition on any calculated mismatch. */
    private function reverifyCalculatedValues(IsoRecord|Record $record): void
    {
        $moduleKey = $record->module?->technical_key;
        $fields = IsoCatalogField::query()->where('status', 'active')
            ->where(fn ($q) => $q->where('module_key', $moduleKey)->orWhere('module_key', 'ALL'))
            ->with('validationRules')->get()
            ->filter(fn ($field) => $field->validationRules->contains(fn ($rule) => $rule->rule_id === 'VR-028'))
            ->values();
        if ($fields->isEmpty()) return;
        try {
            $this->validation->validateVR028((array) ($record->record_data ?? []), $fields->all(), $moduleKey);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw new \DomainException('VR-028: Calculated risk score mismatch; transition blocked. ' . json_encode($e->errors(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    private function createPublishedSnapshot(IsoRecord|Record $record, User $actor): int
    {
        $recordData = (array) ($record->record_data ?? []);
        $metadata = $this->metadataSnapshot($record);
        $snapshot = array_merge($metadata, [
            'record_data' => $recordData,
            'common' => $this->commonSnapshot($record),
            'technical_key' => $record->technical_key,
            'module_id' => $record->module_id,
            'standard_id' => $record->standard_id,
            'edition_id' => $record->edition_id,
            'organisation_id' => $record->organisation_id,
            'catalog_version_id' => $record->catalog_version_id,
            'mapping_id' => $record->mapping_id,
        ]);
        $canonical = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $canonical);
        $next = (int) RecordVersion::where('record_id', $record->id)->max('version_no') + 1;

        $version = RecordVersion::create([
            'record_id' => $record->id,
            'version_no' => max(1, $next),
            'status' => self::STATE_PUBLISHED,
            // record_data kept separate; `metadata_snapshot` carries full snapshot.
            'record_data_snapshot' => $recordData,
            'metadata_snapshot' => array_merge($metadata, ['snapshot' => $snapshot, 'snapshot_checksum' => $checksum]),
            'published_at' => now(),
            'published_by' => $actor->getAuthIdentifier(),
            'content_hash' => $checksum,
        ]);
        return (int) $version->id;
    }

    /** @return array<string, mixed> */
    private function metadataSnapshot(IsoRecord|Record $record): array
    {
        return [
            'technical_key' => $record->technical_key,
            'common_created_by' => $record->common_created_by ?? $record->common_created_by_id,
            'common_approved_by' => $record->common_approved_by ?? $record->common_approved_by_id,
            'common_created_date' => $record->common_created_date,
            'common_approval_date' => $record->common_approval_date,
            'common_review_date' => $record->common_review_date,
            'common_reviewed_by' => $record->common_reviewed_by ?? $record->common_reviewed_by_id,
            'common_status' => $record->status,
            'common_version' => $record->common_version ?? $record->version,
        ];
    }

    /** @return array<string, mixed> */
    private function commonSnapshot(IsoRecord|Record $record): array
    {
        return array_filter([
            'common_department' => $record->common_department, 'common_process' => $record->common_process,
            'common_department_id' => $record->common_department_id, 'common_process_id' => $record->common_process_id,
            'common_responsible_person' => $record->common_responsible_person, 'common_responsible_person_id' => $record->common_responsible_person_id,
            'common_created_by' => $record->common_created_by ?? $record->common_created_by_id,
            'common_approved_by' => $record->common_approved_by ?? $record->common_approved_by_id,
            'common_created_date' => $record->common_created_date, 'common_approval_date' => $record->common_approval_date,
            'common_reviewed_by' => $record->common_reviewed_by ?? $record->common_reviewed_by_id, 'common_review_date' => $record->common_review_date,
            'common_effective_date' => $record->common_effective_date, 'common_expiry_date' => $record->common_expiry_date,
            'common_due_date' => $record->common_due_date, 'common_version' => $record->common_version ?? $record->version,
            'common_risk_level' => $record->common_risk_level, 'common_status' => $record->status,
        ], fn ($value) => $value !== null);
    }

    private function reloadForUpdate(IsoRecord|Record $record): IsoRecord|Record
    {
        $class = $record::class;
        return $class::query()->where('id', $record->id)->lockForUpdate()->firstOrFail();
    }

    private function writeAudit(IsoRecord|Record $record, User $actor, string $targetState, array $before, array $after, ?string $comment, ?string $overrideReason): void
    {
        IsoAuditLog::create([
            'organisation_id' => $record->organisation_id ?? null,
            'actor_id' => $actor->getAuthIdentifier(),
            'event' => 'record.transition.' . $targetState,
            'auditable_type' => $record::class,
            'auditable_id' => $record->id,
            'before_state' => $before,
            'after_state' => [
                'status' => $targetState, 'common_status' => $targetState,
                'approved_by' => $after['common_approved_by'] ?? null,
                'common_approved_by' => $after['common_approved_by'] ?? null,
                'common_approval_date' => $after['common_approval_date'] ?? null,
                'published_snapshot_id' => $after['published_snapshot_id'] ?? null,
                'published_version_id' => $after['published_version_id'] ?? null,
            ],
            'reason' => $overrideReason ?? $comment,
            'ip' => request()->ip(),
            'created_at' => now(),
        ]);

        if (\Illuminate\Support\Facades\Schema::hasTable('iso_record_transitions')) {
            DB::table('iso_record_transitions')->insert([
                'record_id' => $record->id,
                'from_state' => $before['status'],
                'to_state' => $targetState,
                'actor_id' => $actor->getAuthIdentifier(),
                'comment' => $comment ?? $overrideReason,
                'is_override' => $overrideReason !== null && trim((string) $overrideReason) !== '',
                'override_reason' => $overrideReason,
                'created_at' => now(),
            ]);
        }
    }
}

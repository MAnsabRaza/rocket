<?php

namespace App\Repositories\FlinkISO;

use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\FlinkISO\Record;
use App\Models\FlinkISO\RecordAuditLog;
use App\Models\FlinkISO\RecordVersion;
use App\Policies\RecordPolicy;
use App\Services\IsoCatalog\ValidationEngine;
use App\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Record persistence, scoped reads, copy-on-write versions and audited M11 workflow transitions. */
class RecordRepository
{
    private const DRAFT = 'draft'; private const SUBMITTED = 'submitted'; private const REVIEWED = 'reviewed';
    private const APPROVED = 'approved'; private const PUBLISHED = 'published'; private const ARCHIVED = 'archived'; private const RETURNED = 'returned';

    public function __construct(private readonly RecordPolicy $policy, private readonly ValidationEngine $validation) {}

    public function create(array $attributes, User $actor): Record
    {
        $module = IsoCatalogModule::findOrFail($attributes['module_id'] ?? 0);
        Gate::forUser($actor)->authorize('create', [Record::class, $module, $attributes]);
        $standard = \App\Models\IsoCatalogStandard::findOrFail($attributes['standard_id'] ?? 0);
        $edition = \App\Models\IsoCatalogEdition::where('standard_id', $standard->id)->findOrFail($attributes['edition_id'] ?? 0);
        $recordData = (array)($attributes['record_data'] ?? []);
        $common = array_merge([
            'common_status' => self::DRAFT,
            'common_created_by' => $actor->getAuthIdentifier(),
            'common_created_date' => now()->toDateTimeString(),
        ], array_intersect_key($attributes, array_flip([
            'common_department', 'common_process', 'common_responsible_person', 'common_due_date',
            'common_effective_date', 'common_expiry_date', 'common_risk_level', 'common_version',
        ])));
        $common['common_version'] = $common['common_version'] ?? '1';
        $recordData = $this->validateRecordData($recordData, $module->technical_key, $common);
        return DB::transaction(function () use ($attributes, $actor, $module, $standard, $edition, $recordData) {
            $record = Record::create([
                'technical_key' => $attributes['technical_key'] ?? (string)Str::uuid(),
                'module_id' => $module->id, 'standard_id' => $standard->id, 'edition_id' => $edition->id,
                'status' => self::DRAFT, 'common_department' => $attributes['common_department'] ?? null,
                'common_process' => $attributes['common_process'] ?? null,
                'common_responsible_person' => $attributes['common_responsible_person'] ?? null,
                'common_created_by' => $actor->getAuthIdentifier(), 'common_created_date' => now(),
                'common_version' => $attributes['common_version'] ?? '1', 'common_risk_level' => $attributes['common_risk_level'] ?? null,
                'common_due_date' => $attributes['common_due_date'] ?? null, 'common_effective_date' => $attributes['common_effective_date'] ?? null,
                'common_expiry_date' => $attributes['common_expiry_date'] ?? null, 'common_approval_date' => null,
                'record_data' => $recordData,
            ]);
            $this->audit($record, $actor, 'created', null, self::DRAFT, null, ['module' => $module->technical_key]);
            return $record->fresh();
        });
    }

    /** Update only an editable draft/returned record; editing returned moves it back to draft. */
    public function update(Record $record, array $attributes, User $actor): Record
    {
        Gate::forUser($actor)->authorize('update', $record);
        return DB::transaction(function () use ($record, $attributes, $actor) {
            $locked = $this->scopedQuery($actor)->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if (!in_array($locked->status, [self::DRAFT, self::RETURNED], true)) throw new ConflictHttpException('Published records are immutable; start a new version to make changes.');
            $data = array_key_exists('record_data', $attributes) ? (array)$attributes['record_data'] : $locked->record_data;
            $data = $this->validateRecordData($data, $locked->module->technical_key, array_merge($locked->only([
                'common_department', 'common_process', 'common_responsible_person', 'common_created_by', 'common_created_date',
                'common_approved_by', 'common_approval_date', 'common_effective_date', 'common_expiry_date', 'common_due_date', 'common_version', 'common_risk_level',
            ]), ['common_status' => $locked->status], array_intersect_key($attributes, array_flip([
                'common_department', 'common_process', 'common_responsible_person', 'common_approval_date', 'common_effective_date',
                'common_expiry_date', 'common_due_date', 'common_version', 'common_risk_level',
            ]))));
            $before = $locked->status;
            $locked->fill([
                'common_department' => $attributes['common_department'] ?? $locked->common_department,
                'common_process' => $attributes['common_process'] ?? $locked->common_process,
                'common_responsible_person' => $attributes['common_responsible_person'] ?? $locked->common_responsible_person,
                'common_due_date' => $attributes['common_due_date'] ?? $locked->common_due_date,
                'common_effective_date' => $attributes['common_effective_date'] ?? $locked->common_effective_date,
                'common_expiry_date' => $attributes['common_expiry_date'] ?? $locked->common_expiry_date,
                'common_risk_level' => $attributes['common_risk_level'] ?? $locked->common_risk_level,
                'common_version' => $attributes['common_version'] ?? $locked->common_version,
                'record_data' => $data, 'status' => self::DRAFT,
            ])->save();
            if ($before !== self::DRAFT) $this->audit($locked, $actor, 'returned_edit_reopened', $before, self::DRAFT);
            else $this->audit($locked, $actor, 'updated', $before, self::DRAFT);
            return $locked->fresh();
        });
    }

    public function submit(Record $record, User $actor): Record { return $this->transition($record, $actor, 'admin_iso_records_submit', [self::DRAFT], self::SUBMITTED, 'submitted'); }
    public function review(Record $record, User $actor, ?string $comment = null): Record { return $this->transition($record, $actor, 'admin_iso_records_review', [self::SUBMITTED], self::REVIEWED, 'reviewed', $comment); }

    public function approve(Record $record, User $actor, ?string $overrideReason = null, ?string $comment = null): Record
    {
        Gate::forUser($actor)->authorize('admin_iso_records_approve');
        return DB::transaction(function () use ($record, $actor, $overrideReason, $comment) {
            $locked = $this->scopedQuery($actor, 'admin_iso_records_approve')->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($locked, [self::REVIEWED]);
            if ((int) $locked->common_created_by === (int) $actor->getAuthIdentifier()) {
                if (trim((string) $overrideReason) === '') {
                    throw ValidationException::withMessages(['override_reason' => 'Self-approval requires an override reason.']);
                }
                if (!Gate::forUser($actor)->allows('admin_iso_records_approve_override')) {
                    throw ValidationException::withMessages(['override_reason' => 'You do not have permission to override self-approval separation of duties. A different approver must approve this record.']);
                }
            }
            Gate::forUser($actor)->authorize('approve', [$locked, $overrideReason]);
            $locked->record_data = $this->validateCalculatedValues((array) $locked->record_data, $locked->module->technical_key);
            $old = $locked->status;
            $locked->fill(['status' => self::APPROVED, 'common_approved_by' => $actor->getAuthIdentifier(), 'common_approval_date' => now()->toDateString()])->save();
            $selfOverride = (int)$locked->common_created_by === (int)$actor->getAuthIdentifier();
            $this->audit($locked, $actor, 'approved', $old, self::APPROVED, $selfOverride ? $overrideReason : $comment, ['self_approval_override' => $selfOverride, 'override_reason' => $selfOverride ? $overrideReason : null]);
            return $locked->fresh();
        });
    }

    public function publish(Record $record, User $actor): Record
    {
        Gate::forUser($actor)->authorize('admin_iso_records_publish');
        return DB::transaction(function () use ($record, $actor) {
            $locked = $this->scopedQuery($actor, 'admin_iso_records_publish')->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($locked, [self::APPROVED]);
            $locked->record_data = $this->validateCalculatedValues((array) $locked->record_data, $locked->module->technical_key);
            $locked->save();
            $next = (int)$locked->versions()->max('version_no') + 1;
            $snapshotData = $locked->record_data ?? [];
            $metadata = $this->metadataSnapshot($locked);
            $hash = hash('sha256', json_encode(['metadata' => $metadata, 'record_data' => $snapshotData], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $version = RecordVersion::create([
                'record_id' => $locked->id, 'version_no' => $next, 'status' => self::PUBLISHED,
                'record_data_snapshot' => $snapshotData, 'metadata_snapshot' => $metadata,
                'published_at' => now(), 'published_by' => $actor->getAuthIdentifier(), 'content_hash' => $hash,
            ]);
            $old = $locked->status;
            $locked->fill(['status' => self::PUBLISHED, 'current_version_id' => $version->id, 'published_version_id' => $version->id])->save();
            $this->audit($locked, $actor, 'published', $old, self::PUBLISHED, null, ['version_no' => $next, 'content_hash' => $hash]);
            return $locked->fresh();
        });
    }

    /** Begin editing a published record without mutating its immutable published snapshot. */
    public function startNewVersion(Record $record, User $actor): Record
    {
        Gate::forUser($actor)->authorize('update', $record);
        return DB::transaction(function () use ($record, $actor) {
            $locked = $this->scopedQuery($actor)->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($locked, [self::PUBLISHED]);
            $draftNo = (int)$locked->versions()->max('version_no') + 1;
            $draft = RecordVersion::create(['record_id' => $locked->id, 'version_no' => $draftNo, 'status' => self::DRAFT,
                'record_data_snapshot' => $locked->publishedVersion?->record_data_snapshot ?? $locked->record_data,
                'metadata_snapshot' => $locked->publishedVersion?->metadata_snapshot ?? $this->metadataSnapshot($locked)]);
            $locked->fill(['status' => self::DRAFT, 'record_data' => $draft->record_data_snapshot, 'current_version_id' => $draft->id])->save();
            $this->audit($locked, $actor, 'new_version_started', self::PUBLISHED, self::DRAFT, null, ['version_no' => $draftNo]);
            return $locked->fresh();
        });
    }

    public function archive(Record $record, User $actor): Record
    {
        return $this->transition($record, $actor, 'admin_iso_records_publish', [self::PUBLISHED], self::ARCHIVED, 'archived');
    }

    public function returnForRevision(Record $record, User $actor, string $comment): Record
    {
        if (trim($comment) === '') throw ValidationException::withMessages(['comment' => 'A return comment is required.']);
        $permission = Gate::forUser($actor)->allows('admin_iso_records_review') ? 'admin_iso_records_review' : 'admin_iso_records_approve';
        return $this->transition($record, $actor, $permission, [self::SUBMITTED, self::REVIEWED, self::APPROVED], self::RETURNED, 'returned', $comment);
    }

    /** All reads use the same SQL scope as the policy, before pagination. */
    public function getForUser(User $actor, array $filters = []): Builder
    {
        $query = $this->scopedQuery($actor)->with(['module', 'standard', 'edition', 'creator', 'currentVersion']);
        foreach (['module_id', 'standard_id', 'edition_id', 'status'] as $key) if (isset($filters[$key])) $query->where($key, $filters[$key]);
        foreach (['department' => 'common_department', 'process' => 'common_process'] as $filter => $column) if (isset($filters[$filter])) $query->where($column, $filters[$filter]);
        if (!empty($filters['date_from'])) $query->whereDate('common_created_date', '>=', $filters['date_from']);
        if (!empty($filters['date_to'])) $query->whereDate('common_created_date', '<=', $filters['date_to']);
        return $query->orderByDesc('updated_at');
    }

    public function getVersionHistory(Record $record, User $actor): Collection
    {
        Gate::forUser($actor)->authorize('view', $record);
        return $record->versions()->with('publisher')->get();
    }

    /** Restore an old snapshot as a new editable draft; the historical version is never changed. */
    public function rollbackToVersion(Record $record, RecordVersion $version, User $actor): Record
    {
        Gate::forUser($actor)->authorize('admin_iso_records_rollback');
        return DB::transaction(function () use ($record, $version, $actor) {
            $locked = $this->scopedQuery($actor, 'admin_iso_records_rollback')->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ((int)$version->record_id !== (int)$locked->id) throw new AuthorizationException('Version does not belong to this record.');
            $source = RecordVersion::query()->where('record_id', $locked->id)->whereKey($version->id)->firstOrFail();
            $old = $locked->status;
            $next = (int)$locked->versions()->max('version_no') + 1;
            $draft = RecordVersion::create([
                'record_id' => $locked->id, 'version_no' => $next, 'status' => self::DRAFT,
                'record_data_snapshot' => $source->record_data_snapshot, 'metadata_snapshot' => $source->metadata_snapshot,
            ]);
            $snapshotMetadata = (array)$source->metadata_snapshot;
            $mutableMetadata = array_intersect_key($snapshotMetadata, array_flip([
                'common_department', 'common_process', 'common_responsible_person', 'common_effective_date',
                'common_expiry_date', 'common_due_date', 'common_version', 'common_risk_level',
            ]));
            $locked->fill($mutableMetadata + ['record_data' => $source->record_data_snapshot, 'status' => self::DRAFT, 'current_version_id' => $draft->id])->save();
            $this->audit($locked, $actor, 'version_rollback_to_draft', $old, self::DRAFT, null, ['source_version_id' => $source->id, 'new_version_no' => $next]);
            return $locked->fresh();
        });
    }

    private function transition(Record $record, User $actor, string $permission, array $from, string $to, string $action, ?string $comment = null): Record
    {
        Gate::forUser($actor)->authorize($permission);
        return DB::transaction(function () use ($record, $actor, $permission, $from, $to, $action, $comment) {
            $locked = $this->scopedQuery($actor, $permission)->whereKey($record->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($locked, $from); $old = $locked->status;
            $locked->record_data = $this->validateCalculatedValues((array)$locked->record_data, $locked->module->technical_key);
            $locked->status = $to; $locked->save(); $this->audit($locked, $actor, $action, $old, $to, $comment);
            return $locked->fresh();
        });
    }

    private function scopedQuery(User $actor, ?string $ability = null): Builder
    {
        if ($ability !== null) Gate::forUser($actor)->authorize($ability);
        return $this->policy->scopeForUser($actor, Record::query());
    }

    private function validateRecordData(array $data, string $moduleKey, array $common = []): array
    {
        $fields = IsoCatalogField::active()->where(fn($q) => $q->where('module_key', $moduleKey)->orWhere('module_key', 'ALL'))
            ->with(['validationRules', 'dependencies'])->get();
        if ($fields->isEmpty()) throw ValidationException::withMessages(['catalog' => 'No published active catalog fields are available for this module.']);
        $allowed = array_fill_keys($fields->pluck('technical_key')->all(), true);
        $unknown = array_values(array_filter(array_keys($data), fn ($key) => !isset($allowed[$key])));
        if ($unknown) {
            throw ValidationException::withMessages(['record_data' => 'Fields are not in the active catalog: ' . implode(', ', $unknown)]);
        }
        $validated = $this->validation->validate(array_merge($common, $data), $fields, $moduleKey);
        // Persist only values returned by the catalog validator; do not merge raw request values back in.
        return array_intersect_key($validated, array_fill_keys(array_keys($data), true));
    }

    /** Workflow transitions re-verify VR-028 rather than trusting stored calculated values. */
    private function validateCalculatedValues(array $data, string $moduleKey): array
    {
        $fields = IsoCatalogField::active()->where(fn($q) => $q->where('module_key', $moduleKey)->orWhere('module_key', 'ALL'))
            ->with('validationRules')->get();
        $usesCalculatedValues = $fields->contains(fn($field) => $field->validationRules->contains(fn($rule) => $rule->rule_id === 'VR-028'));
        return $usesCalculatedValues ? $this->validation->normalizeCalculatedValues($data, $fields, true) : $data;
    }

    private function assertStatus(Record $record, array $allowed): void
    {
        if (!in_array($record->status, $allowed, true)) throw new ConflictHttpException('Invalid ISO record lifecycle transition.');
    }

    private function audit(Record $record, User $actor, string $action, ?string $old, ?string $new, ?string $comment = null, array $metadata = []): void
    {
        RecordAuditLog::create(['record_id' => $record->id, 'user_id' => $actor->getAuthIdentifier(), 'action' => $action,
            'old_status' => $old, 'new_status' => $new, 'comment' => $comment, 'metadata' => $metadata]);
    }

    private function metadataSnapshot(Record $record): array
    {
        return $record->only(['technical_key', 'module_id', 'standard_id', 'edition_id', 'common_department', 'common_process',
            'common_responsible_person', 'common_created_by', 'common_approved_by', 'common_created_date', 'common_effective_date',
            'common_expiry_date', 'common_due_date', 'common_approval_date', 'common_version', 'common_risk_level']);
    }
}

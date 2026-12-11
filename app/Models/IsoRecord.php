<?php

namespace App\Models;

use App\Models\FlinkISO\Record;
use App\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * M12.4 name for the ISO record model.
 *
 * The M12.1/M12.2 table is `iso_records` and the existing model is
 * `App\Models\FlinkISO\Record`. R10 forbids modifying it, so this additive
 * subclass reuses it and adds the workflow immutability guard + scopes.
 *
 * NOTE: `common_status` mirrors `status`; `published_snapshot_id` mirrors
 * `published_version_id`. `snapshot_checksum` maps to `iso_record_versions.content_hash`.
 */
class IsoRecord extends Record
{
    protected $table = 'iso_records';

    protected static function booted(): void
    {
        static::updating(function (self $record): void {
            $original = $record->getOriginal('status');
            if (in_array($original, ['published', 'archived'], true)) throw new \DomainException('Published or archived records are immutable; use a new version.');
        });
        static::deleting(function (self $record): void {
            if (in_array($record->status, ['published', 'archived'], true) || in_array($record->getOriginal('status'), ['published', 'archived'], true)) {
                throw new \DomainException('Published or archived records cannot be deleted.');
            }
        });
    }

    /** admin: no filter. */
    public function scopeAdmin(Builder $query): Builder { return $query; }
    /** quality_manager: no filter (permission checks remain). */
    public function scopeQualityManager(Builder $query): Builder { return $query; }
    /** auditor: no filter; read-only enforced separately. */
    public function scopeAuditor(Builder $query): Builder { return $query; }

    /** process_owner: common_department OR common_process match; no role name here. */
    public function scopeProcessOwner(Builder $query, User $user): Builder
    {
        $department = $user->department_id ?? null;
        $process = $user->process_id ?? null;
        $departmentId = $user->department_id ?? null;
        $processId = $user->process_id ?? null;

        return $query->where(function (Builder $scope) use ($user, $department, $process, $departmentId, $processId) {
            $applied = false;
            if ($department !== null && $department !== '') { $scope->where('common_department', (string) $department); $applied = true; }
            if ($process !== null && $process !== '') { $scope->orWhere('common_process', (string) $process); $applied = true; }
            if ($departmentId !== null) { $scope->orWhere('common_department_id', (string) $departmentId); $applied = true; }
            if ($processId !== null) { $scope->orWhere('common_process_id', (string) $processId); $applied = true; }

            // Rocket LMS users + M12.1 scope assignments. Applied inside OR.
            $assignments = \Illuminate\Support\Facades\DB::table('iso_record_scope_assignments')->where('user_id', $user->getAuthIdentifier());
            $departments = (clone $assignments)->where('scope_type', 'department')->pluck('scope_ref');
            $processes = (clone $assignments)->where('scope_type', 'process')->pluck('scope_ref');
            if ($departments->isNotEmpty()) { $scope->orWhereIn('common_department', $departments->all()); $applied = true; }
            if ($processes->isNotEmpty()) { $scope->orWhereIn('common_process', $processes->all()); $applied = true; }

            if (!$applied) $scope->whereRaw('1 = 0');
        });
    }

    public function signatures() { return $this->hasMany(\App\Models\IsoRecordSignature::class, 'record_id'); }
    public function scopeCommonStatus(Builder $query, string $status): Builder { return $query->where('common_status', $status)->where('status', $status); }

    /** Human-readable state; `status` remains canonical, `common_status` mirrors it. */
    public function getWorkflowStateAttribute(): string { return (string) ($this->status ?: $this->common_status ?: 'draft'); }
}

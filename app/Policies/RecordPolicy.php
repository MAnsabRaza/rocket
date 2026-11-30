<?php

namespace App\Policies;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\Models\IsoCatalogModule;

/** Permission-driven policy/query scope for M11 Section 9.6; no role names are inspected. */
class RecordPolicy
{
    public function viewAny($user): bool { return $user->can('admin_iso_records_list'); }
    /** Creation is checked with the target module and ownership metadata, before insert. */
    public function create($user, IsoCatalogModule $module, array $attributes = []): bool
    {
        if (!$user->can('admin_iso_records_manage')) return false;
        if ($this->hasUnrestrictedScope($user)) return true;
        if ($this->isReadOnlyAuditor($user)) return $module->technical_key === 'internal_audit';

        return $this->matchesAssignedScope($user, $attributes['common_department'] ?? null, $attributes['common_process'] ?? null);
    }
    public function import($user): bool { return $user->can('admin_iso_records_import'); }
    public function export($user): bool { return $user->can('admin_iso_records_export'); }

    /** VR-027: the author cannot approve their own record without permission and an explicit reason. */
    public function approve($user, Model $record, ?string $overrideReason = null): bool
    {
        if (!$user->can('admin_iso_records_approve')) return false;
        if ((int)$record->common_created_by !== (int)$user->getAuthIdentifier()) return true;
        return trim((string)$overrideReason) !== '' && $user->can('admin_iso_records_approve_override');
    }

    public function view($user, Model $record): bool
    {
        if (!$user->can('admin_iso_records_list')) return false;
        if ($this->hasUnrestrictedScope($user) || $this->isReadOnlyAuditor($user)) return true;
        return $this->matchesOwnerScope($user, $record);
    }

    public function update($user, Model $record): bool
    {
        if ($this->hasUnrestrictedScope($user)) return true;
        if ($user->can('admin_iso_records_manage') && $this->matchesOwnerScope($user, $record)) return true;
        // Permission signature, not role identity: auditor exception is manage + list/export without submit.
        return $this->isInternalAuditRecord($record)
            && $user->can('admin_iso_records_manage')
            && $user->can('admin_iso_records_list')
            && $user->can('admin_iso_records_export')
            && !$user->can('admin_iso_records_submit');
    }

    /** Restrict a record query before pagination/export; caller must pass a catalog record model query. */
    public function scopeQuery($user, Builder $query): Builder
    {
        return $this->scopeForUser($user, $query);
    }

    /** Apply M11's record scope directly in SQL before pagination/export. */
    public function scopeForUser($user, Builder $query): Builder
    {
        if (!$user->can('admin_iso_records_list')) return $query->whereRaw('1 = 0');
        if ($this->hasUnrestrictedScope($user) || $this->isReadOnlyAuditor($user)) return $query;
        $assignments = \Illuminate\Support\Facades\DB::table('iso_record_scope_assignments')->where('user_id', $user->getAuthIdentifier());
        $departments = (clone $assignments)->where('scope_type', 'department')->pluck('scope_ref');
        $processes = (clone $assignments)->where('scope_type', 'process')->pluck('scope_ref');
        if ($departments->isEmpty() && $processes->isEmpty()) return $query->whereRaw('1 = 0');
        return $query->where(function (Builder $scope) use ($departments, $processes) {
            if ($departments->isNotEmpty()) $scope->whereIn('common_department', $departments);
            if ($processes->isNotEmpty()) $scope->orWhereIn('common_process', $processes);
        });
    }

    private function hasUnrestrictedScope($user): bool
    {
        return $user->can('admin_iso_records_manage')
            && ($user->can('admin_iso_records_review') || $user->can('admin_iso_records_approve') || $user->can('admin_iso_records_publish'));
    }

    private function isReadOnlyAuditor($user): bool
    {
        return $user->can('admin_iso_records_list') && $user->can('admin_iso_records_export') && !$user->can('admin_iso_records_submit');
    }

    private function matchesOwnerScope($user, Model $record): bool
    {
        return $this->matchesAssignedScope($user, $record->common_department, $record->common_process);
    }

    private function matchesAssignedScope($user, $department, $process): bool
    {
        $scopes = \Illuminate\Support\Facades\DB::table('iso_record_scope_assignments')->where('user_id', $user->getAuthIdentifier());
        $departmentMatches = $department !== null && (clone $scopes)->where('scope_type', 'department')->where('scope_ref', (string)$department)->exists();
        $processMatches = $process !== null && (clone $scopes)->where('scope_type', 'process')->where('scope_ref', (string)$process)->exists();
        return $departmentMatches || $processMatches;
    }

    private function isInternalAuditRecord(Model $record): bool
    {
        // M11 stores internal-audit findings inside the internal_audit module's JSON record_data.
        // The module relation is the canonical module discriminator in the record schema.
        return ($record->module_key ?? $record->module?->technical_key) === 'internal_audit';
    }
}

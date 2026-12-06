<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoRecord;
use App\Models\FlinkISO\Record;
use App\Policies\RecordPolicy;
use App\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Record-level scoping. SQL scope, not Blade if-statements. No role name in
 * controllers; permissions decide. Uses `iso_record_scope_assignments`.
 */
class RecordScopeService
{
    public function __construct(private readonly RecordPolicy $policy) {}

    public function applyScope(Builder $query, User $user): Builder
    {
        // Existing M12.1 policy is authoritative for Rocket LMS users + assignments.
        if (!$user->can('admin_iso_records_list')) return $query->whereRaw('1 = 0');
        // R9: admin sees all. Permission-driven; no role name.
        $unrestricted = $user->can('admin_iso_records_manage') && ($user->can('admin_iso_records_review') || $user->can('admin_iso_records_approve') || $user->can('admin_iso_records_publish'));
        if ($unrestricted) return $query;
        return $this->policy->scopeForUser($user, $query);
    }

    /** admin. */
    public function admin(Builder $query): Builder { return $query; }
    /** quality_manager. */
    public function qualityManager(Builder $query): Builder { return $query; }
    /** auditor read-only. */
    public function auditor(Builder $query): Builder { return $query; }

    public function processOwner(Builder $query, User $user): Builder
    {
        $model = $query->getModel();
        if ($model instanceof IsoRecord) return $model->scopeProcessOwner($query, $user);
        // `Record` base model + M12.1 table.
        return (new IsoRecord())->scopeProcessOwner($query, $user);
    }

    public function auditorReadOnly(User $user): bool { return !Gate::forUser($user)->allows('admin_iso_records_manage'); }
}

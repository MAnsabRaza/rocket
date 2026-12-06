<?php

namespace App\Models\FlinkISO;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class Record extends Model
{
    use SoftDeletes;
    use HasFactory;
    protected $table = 'iso_records'; protected $guarded = ['id'];
    protected $casts = ['record_data' => 'array', 'common_created_date' => 'datetime', 'common_effective_date' => 'date', 'common_expiry_date' => 'date', 'common_due_date' => 'date', 'common_approval_date' => 'date'];
    public function module() { return $this->belongsTo(IsoCatalogModule::class, 'module_id'); }
    public function standard() { return $this->belongsTo(IsoCatalogStandard::class, 'standard_id'); }
    public function edition() { return $this->belongsTo(IsoCatalogEdition::class, 'edition_id'); }
    public function department() { return $this->belongsTo(Department::class, 'common_department', 'id'); }
    public function process() { return $this->belongsTo(Process::class, 'common_process', 'id'); }
    public function responsiblePerson() { return $this->belongsTo(User::class, 'common_responsible_person'); }
    public function creator() { return $this->belongsTo(User::class, 'common_created_by'); }
    public function approver() { return $this->belongsTo(User::class, 'common_approved_by'); }
    public function currentVersion() { return $this->belongsTo(RecordVersion::class, 'current_version_id'); }
    public function publishedVersion() { return $this->belongsTo(RecordVersion::class, 'published_version_id'); }
    public function versions() { return $this->hasMany(RecordVersion::class, 'record_id')->orderByDesc('version_no'); }
    public function auditEntries() { return $this->hasMany(RecordAuditLog::class, 'record_id')->orderByDesc('id'); }
    public function scopeForModule($query, int $moduleId) { return $query->where('module_id', $moduleId); }
    public function scopeStatus($query, string $status) { return $query->where('status', $status); }
    /** Null organisation preserves the single-organisation installation behaviour. */
    public function scopeForOrganisation($query, ?int $organisationId)
    {
        if ($organisationId === null) return $query;
        if (!\Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'organisation_id')) {
            throw new \LogicException('Organisation scoping requires the M12 organisation_id migration.');
        }
        return $query->where('organisation_id', $organisationId);
    }

    /** Process owners may open records assigned to either one of their departments or processes. */
    public function scopeForProcessOwner($query, $user)
    {
        $departmentIds = method_exists($user, 'departments') ? $user->departments()->pluck('id') : collect();
        $processIds = method_exists($user, 'processes') ? $user->processes()->pluck('id') : collect();

        return $query->where(function ($scope) use ($departmentIds, $processIds) {
            if ($departmentIds->isNotEmpty()) $scope->whereIn('common_department', $departmentIds);
            if ($processIds->isNotEmpty()) {
                $departmentIds->isNotEmpty()
                    ? $scope->orWhereIn('common_process', $processIds)
                    : $scope->whereIn('common_process', $processIds);
            }
            if ($departmentIds->isEmpty() && $processIds->isEmpty()) $scope->whereRaw('1 = 0');
        });
    }
}

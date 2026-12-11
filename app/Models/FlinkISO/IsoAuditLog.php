<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class IsoAuditLog extends Model
{
    public $timestamps = false;
    protected $table = 'iso_audit_log';
    protected $guarded = ['id'];
    protected $casts = ['before_state'=>'array','after_state'=>'array','created_at'=>'datetime'];

    /** Audit rows are append-only. Database triggers in the matching migration enforce this for raw SQL too. */
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \DomainException('ISO audit log entries are append-only and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new \DomainException('ISO audit log entries are append-only and cannot be deleted.');
        });
    }
}

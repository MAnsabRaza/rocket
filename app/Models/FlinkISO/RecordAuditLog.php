<?php

namespace App\Models\FlinkISO;

use App\User;
use Illuminate\Database\Eloquent\Model;

class RecordAuditLog extends Model
{
    protected $table = 'iso_record_audit_log'; protected $guarded = ['id']; protected $casts = ['metadata' => 'array'];
    public function record() { return $this->belongsTo(Record::class, 'record_id'); }
    public function actor() { return $this->belongsTo(User::class, 'user_id'); }

    /** Audit rows are append-only. Database triggers in the matching migration enforce this for raw SQL too. */
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \DomainException('ISO record audit log entries are append-only and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new \DomainException('ISO record audit log entries are append-only and cannot be deleted.');
        });
    }
}

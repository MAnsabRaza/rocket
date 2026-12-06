<?php

namespace App\Models\FlinkISO;

use App\User;
use Illuminate\Database\Eloquent\Model;

class RecordAuditLog extends Model
{
    protected $table = 'iso_record_audit_log'; protected $guarded = ['id']; protected $casts = ['metadata' => 'array'];
    public function record() { return $this->belongsTo(Record::class, 'record_id'); }
    public function actor() { return $this->belongsTo(User::class, 'user_id'); }
}

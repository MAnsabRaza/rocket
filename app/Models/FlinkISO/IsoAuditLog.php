<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class IsoAuditLog extends Model
{
    public $timestamps = false;
    protected $table = 'iso_audit_log';
    protected $guarded = ['id'];
    protected $casts = ['before_state'=>'array','after_state'=>'array','created_at'=>'datetime'];
}

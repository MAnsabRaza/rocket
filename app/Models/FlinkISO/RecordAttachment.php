<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class RecordAttachment extends Model
{
    public $timestamps = false;
    protected $table = 'iso_record_attachments';
    protected $guarded = ['id'];
    protected $casts = ['created_at'=>'datetime'];
    public function record() { return $this->belongsTo(Record::class, 'record_id'); }
}

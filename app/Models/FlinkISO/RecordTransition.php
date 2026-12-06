<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class RecordTransition extends Model
{
    public $timestamps = false;
    protected $table = 'iso_record_transitions';
    protected $guarded = ['id'];
    protected $casts = ['is_override'=>'boolean','created_at'=>'datetime'];
    public function record() { return $this->belongsTo(Record::class, 'record_id'); }
}

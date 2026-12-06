<?php
namespace App\Models\FlinkISO;
use Illuminate\Database\Eloquent\Model;
class RecordValue extends Model
{
    public $timestamps = false;
    protected $table = 'iso_record_values';
    protected $guarded = ['id'];
    protected $casts = ['value_decimal'=>'decimal:6','value_date'=>'date','value_datetime'=>'datetime','value_boolean'=>'boolean','value_json'=>'array'];
    public function record() { return $this->belongsTo(Record::class, 'record_id'); }
    public function field() { return $this->belongsTo(\App\Models\IsoCatalogField::class, 'field_id'); }
}

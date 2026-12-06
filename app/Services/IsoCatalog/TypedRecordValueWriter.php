<?php
namespace App\Services\IsoCatalog;

use App\Models\FlinkISO\Record;
use App\Models\FlinkISO\RecordValue;
use App\Models\IsoCatalogField;
use App\Models\FlinkISO\IsoAuditLog;
use Illuminate\Support\Facades\DB;

/** Enforces one typed storage slot per field before any EAV write. */
class TypedRecordValueWriter
{
    private const TYPE_COLUMN = [
        'text'=>'value_text','string'=>'value_string','enum'=>'value_string','date'=>'value_date','datetime'=>'value_datetime',
        'integer'=>'value_integer','decimal'=>'value_decimal','boolean'=>'value_boolean','json'=>'value_json',
        'relation:users'=>'relation_user_id','relation:departments'=>'relation_department_id','relation:processes'=>'relation_process_id',
    ];
    private const VALUE_COLUMNS = ['value_string','value_text','value_integer','value_decimal','value_date','value_datetime','value_boolean','value_json','relation_user_id','relation_department_id','relation_process_id'];

    public function write(Record $record, array $values, int $actorId): void
    {
        DB::transaction(function () use ($record,$values,$actorId) {
            foreach ($values as $key => $value) {
                $field = IsoCatalogField::where('technical_key',$key)->firstOrFail();
                $policy = $field->write_policy ?? 'ordinary';
                if ($policy === 'workflow_only') throw new \DomainException("{$key} is writable only by a workflow transition.");
                if ($policy === 'system_only') continue; // Server owned input is ignored.
                $column = self::TYPE_COLUMN[$field->data_type] ?? null;
                if (!$column) {
                    if (str_starts_with($field->data_type,'string:')) $column = 'value_string';
                    elseif (str_starts_with($field->data_type,'relation:')) $column = self::TYPE_COLUMN[$field->data_type] ?? null;
                }
                if (!$column) throw new \DomainException("No typed storage mapping for {$field->data_type}.");
                $payload = array_fill_keys(self::VALUE_COLUMNS,null);
                $payload[$column] = $value;
                $nonNull = count(array_filter($payload, static fn($v) => $v !== null));
                if ($nonNull !== 1) throw new \DomainException('Exactly one typed value column must be populated.');
                $before = RecordValue::where('record_id',$record->id)->where('field_id',$field->id)->first()?->only(self::VALUE_COLUMNS);
                RecordValue::updateOrCreate(['record_id'=>$record->id,'field_id'=>$field->id], ['technical_key'=>$key]+$payload);
                if ($field->audit_required ?? true) IsoAuditLog::create(['actor_id'=>$actorId,'event'=>'record.field.updated','auditable_type'=>Record::class,'auditable_id'=>$record->id,'before_state'=>$before,'after_state'=>[$key=>$value],'created_at'=>now()]);
            }
        });
    }
}

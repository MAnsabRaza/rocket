<?php
namespace App\Repositories\FlinkISO;
use App\Models\FlinkISO\Record;
use App\Repositories\FlinkISO\Contracts\RecordValueRepositoryInterface;
use App\Services\IsoCatalog\TypedRecordValueWriter;
class RecordValueRepository implements RecordValueRepositoryInterface
{
    public function __construct(private TypedRecordValueWriter $writer) {}
    public function saveValues(Record $record, array $values, int $actorId): void { $this->writer->write($record,$values,$actorId); }
}

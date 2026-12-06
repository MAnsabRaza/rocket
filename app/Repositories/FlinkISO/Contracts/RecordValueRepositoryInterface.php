<?php
namespace App\Repositories\FlinkISO\Contracts;
use App\Models\FlinkISO\Record;
interface RecordValueRepositoryInterface { public function saveValues(Record $record, array $values, int $actorId): void; }

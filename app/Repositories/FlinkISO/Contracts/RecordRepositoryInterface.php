<?php
namespace App\Repositories\FlinkISO\Contracts;
use App\Models\FlinkISO\Record;
use App\Models\FlinkISO\RecordVersion;
interface RecordRepositoryInterface
{
    public function createDraft(array $common, array $moduleValues, int $actorId): Record;
    public function saveValues(Record $record, array $values, int $actorId): void;
    public function newVersion(Record $published, int $actorId): Record;
    public function publishSnapshot(Record $record, int $actorId): RecordVersion;
    public function findForUser(int $recordId, $user): ?Record;
}

<?php

namespace App\Events\FlinkISO;

use App\Models\FlinkISO\Record;
use App\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Generic notification event emitted only after a workflow repository transaction commits. */
class RecordWorkflowTransitioned
{
    use Dispatchable, SerializesModels;
    public function __construct(public Record $record, public User $actor, public string $action, public ?string $comment = null) {}
}

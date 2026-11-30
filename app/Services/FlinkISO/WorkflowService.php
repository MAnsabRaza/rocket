<?php

namespace App\Services\FlinkISO;

use App\Models\FlinkISO\Record;
use App\Repositories\FlinkISO\RecordRepository;
use App\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** M11 state machine façade; allowed edges and permission names live in config/flinkiso_workflow.php. */
class WorkflowService
{
    public function __construct(private readonly RecordRepository $records) {}

    public function submit(Record $record, User $actor): WorkflowResult { return $this->run('submit', $record, $actor); }
    public function review(Record $record, User $actor, ?string $comment = null): WorkflowResult { return $this->run('review', $record, $actor, $comment); }
    public function approve(Record $record, User $actor, ?string $comment = null, ?string $overrideReason = null): WorkflowResult { return $this->run('approve', $record, $actor, $comment, $overrideReason); }
    public function publish(Record $record, User $actor): WorkflowResult { return $this->run('publish', $record, $actor); }
    public function archive(Record $record, User $actor): WorkflowResult { return $this->run('archive', $record, $actor); }
    public function returnForRevision(Record $record, User $actor, string $comment): WorkflowResult { return $this->run('return', $record, $actor, $comment); }

    private function run(string $action, Record $record, User $actor, ?string $comment = null, ?string $overrideReason = null): WorkflowResult
    {
        $transition = config("flinkiso_workflow.transitions.{$action}");
        if (!$transition || !in_array($record->status, $transition['from'], true)) return WorkflowResult::failure(__('flinkiso.workflow.invalid_transition'));
        if ($action === 'return' && trim((string)$comment) === '') return WorkflowResult::failure(__('flinkiso.workflow.return_comment_required'));
        if ($transition['permission'] !== null && !Gate::forUser($actor)->allows($transition['permission'])) return WorkflowResult::failure(__('flinkiso.workflow.forbidden'));
        if ($action === 'return') {
            $reviewer = Gate::forUser($actor)->allows('admin_iso_records_review');
            $approver = Gate::forUser($actor)->allows('admin_iso_records_approve');
            if (!$reviewer && !$approver) return WorkflowResult::failure(__('flinkiso.workflow.forbidden'));
        }
        try {
            $updated = match ($action) {
                'submit' => $this->records->submit($record, $actor),
                'review' => $this->records->review($record, $actor, $comment),
                'approve' => $this->records->approve($record, $actor, $overrideReason, $comment),
                'publish' => $this->records->publish($record, $actor),
                'archive' => $this->records->archive($record, $actor),
                'return' => $this->records->returnForRevision($record, $actor, (string)$comment),
            };
            $eventClass = 'App\\Events\\FlinkISO\\Record' . ucfirst($transition['event']);
            event(new $eventClass($updated, $actor, $transition['event'], $comment));
            return WorkflowResult::success($updated, __('flinkiso.workflow.completed'));
        } catch (AuthorizationException $e) {
            return WorkflowResult::failure($e->getMessage() ?: __('flinkiso.workflow.forbidden'));
        } catch (ValidationException $e) {
            return WorkflowResult::failure(collect($e->errors())->flatten()->first() ?: __('flinkiso.workflow.validation_failed'));
        } catch (HttpExceptionInterface $e) {
            return WorkflowResult::failure($e->getMessage() ?: __('flinkiso.workflow.invalid_transition'));
        } catch (Throwable $e) {
            report($e);
            return WorkflowResult::failure(__('flinkiso.workflow.failed'));
        }
    }
}

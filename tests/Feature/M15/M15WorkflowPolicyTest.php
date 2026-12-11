<?php

namespace Tests\Feature\M15;

use App\Services\FlinkISO\WorkflowService;
use App\Services\IsoCatalog\WorkflowEngine;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M15.2 W1-W4 — workflow policy: allowed edges, denied edges, return flow and
 * publish/archive boundaries against the M11 v1.4.3 §9.5 matrix.
 * Verification only: config/flinkiso_workflow.php and the engine are unchanged.
 */
class M15WorkflowPolicyTest extends TestCase
{
    use RefreshDatabase;
    use M15SecuritySupport;

    private User $admin;
    private User $manager;
    private User $manager2;
    private User $auditor;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIsoAuthority();
        $this->admin = $this->makeUser(1, 'admin');
        $this->manager = $this->makeUser(2, 'quality_manager');
        $this->manager2 = $this->makeUser(12, 'quality_manager');
        $this->auditor = $this->makeUser(3, 'auditor');
        $this->owner = $this->makeUser(10, 'process_owner');
    }

    private function workflow(): WorkflowEngine
    {
        return app(WorkflowEngine::class);
    }

    /** W1 — config and engine agree, and every permitted edge executes for an authorised role. */
    public function testW1AllowedTransitionsExecute(): void
    {
        $config = config('flinkiso_workflow.transitions');

        $this->assertSame(['draft'], $config['submit']['from']);
        $this->assertSame('submitted', $config['submit']['to']);
        $this->assertSame('admin_iso_records_submit', $config['submit']['permission']);

        $this->assertSame(['submitted'], $config['review']['from']);
        $this->assertSame('reviewed', $config['review']['to']);
        $this->assertSame('admin_iso_records_review', $config['review']['permission']);

        $this->assertSame(['reviewed'], $config['approve']['from']);
        $this->assertSame('approved', $config['approve']['to']);
        $this->assertSame('admin_iso_records_approve', $config['approve']['permission']);

        $this->assertSame(['approved'], $config['publish']['from']);
        $this->assertSame('published', $config['publish']['to']);
        $this->assertSame('admin_iso_records_publish', $config['publish']['permission']);

        $this->assertSame(['published'], $config['archive']['from']);
        $this->assertSame('archived', $config['archive']['to']);
        $this->assertSame('admin_iso_records_publish', $config['archive']['permission']);

        $this->assertSame(['submitted', 'reviewed', 'approved'], $config['return']['from']);
        $this->assertSame('returned', $config['return']['to']);

        // The engine's static matrix carries the same edges.
        $this->assertSame(['submitted'], WorkflowEngine::VALID_TRANSITIONS['draft']);
        $this->assertSame(['reviewed', 'returned'], WorkflowEngine::VALID_TRANSITIONS['submitted']);
        $this->assertSame(['approved', 'returned'], WorkflowEngine::VALID_TRANSITIONS['reviewed']);
        $this->assertSame(['published', 'returned'], WorkflowEngine::VALID_TRANSITIONS['approved']);
        $this->assertSame(['archived'], WorkflowEngine::VALID_TRANSITIONS['published']);
        $this->assertSame([], WorkflowEngine::VALID_TRANSITIONS['archived']);
        $this->assertSame(['draft'], WorkflowEngine::VALID_TRANSITIONS['returned']);

        // Quality Manager may execute the whole lifecycle (approval by a second QM).
        $record = $this->makeRecord('W1', 'planning', [], $this->manager);
        $workflow = $this->workflow();

        $record = $workflow->transition($record, 'submitted', $this->manager);
        $this->assertSame('submitted', $record->status);

        $record = $workflow->transition($record, 'reviewed', $this->manager);
        $this->assertSame('reviewed', $record->status);

        $record = $workflow->transition($record, 'approved', $this->manager2);
        $this->assertSame('approved', $record->status);

        $record = $workflow->transition($record, 'published', $this->manager);
        $this->assertSame('published', $record->status);

        $record = $workflow->transition($record, 'archived', $this->manager);
        $this->assertSame('archived', $record->status);
    }

    /** W2 — edges outside the matrix are refused even for a fully privileged role. */
    public function testW2InvalidTransitionsAreRejected(): void
    {
        $workflow = $this->workflow();
        $draft = $this->makeRecord('W2', 'planning', [], $this->manager);

        try {
            $workflow->transition($draft, 'approved', $this->manager);
            $this->fail('draft -> approved must be rejected.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Invalid transition', $e->getMessage());
        }

        try {
            $workflow->transition($draft, 'not_a_state', $this->manager);
            $this->fail('Unknown state must be rejected.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Unknown workflow state', $e->getMessage());
        }

        $approved = $this->makeRecord('W2-AP', 'planning', [], $this->manager);
        $approved = $workflow->transition($approved, 'submitted', $this->manager);
        $approved = $workflow->transition($approved, 'reviewed', $this->manager);
        $approved = $workflow->transition($approved, 'approved', $this->manager2);

        try {
            $workflow->transition($approved, 'archived', $this->manager);
            $this->fail('approved -> archived must be rejected (publish first).');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Invalid transition', $e->getMessage());
        }

        $archived = $workflow->transition($workflow->transition($approved, 'published', $this->manager), 'archived', $this->manager);
        foreach (['draft', 'submitted', 'reviewed', 'approved', 'published'] as $target) {
            try {
                $workflow->transition($archived, $target, $this->admin);
                $this->fail("archived -> {$target} must be rejected.");
            } catch (\DomainException $e) {
                $this->assertStringContainsString('Invalid transition', $e->getMessage());
            }
        }
    }

    /** W3 — return-for-revision: reviewer/approver only, comment required, published cannot be returned. */
    public function testW3ReturnFlowPolicy(): void
    {
        $workflow = $this->workflow();
        $service = app(WorkflowService::class);

        // A return comment is mandatory.
        $submitted = $this->makeRecord('W3-A', 'planning', [], $this->manager);
        $submitted = $workflow->transition($submitted, 'submitted', $this->manager);
        $blank = $service->returnForRevision($submitted, $this->manager, '   ');
        $this->assertFalse($blank->success);
        $this->assertSame(__('flinkiso.workflow.return_comment_required'), $blank->message);

        // Reviewer can return from submitted.
        $returned = $service->returnForRevision($submitted, $this->manager, 'Needs correction');
        $this->assertTrue($returned->success);
        $this->assertSame('returned', $returned->record->status);

        // The owner can reopen the returned record to draft (manage permission).
        $reopened = $workflow->transition($returned->record, 'draft', $this->owner);
        $this->assertSame('draft', $reopened->status);

        // Reviewer can return from reviewed; approver can return from approved.
        $reviewed = $workflow->transition(
            $workflow->transition($this->makeRecord('W3-B', 'planning', [], $this->manager), 'submitted', $this->manager),
            'reviewed', $this->manager
        );
        $this->assertSame('returned', $workflow->transition($reviewed, 'returned', $this->manager, 'Fix evidence')->status);

        $approved = $workflow->transition(
            $workflow->transition(
                $workflow->transition($this->makeRecord('W3-C', 'planning', [], $this->manager), 'submitted', $this->manager),
                'reviewed', $this->manager
            ),
            'approved', $this->manager2
        );
        $this->assertSame('returned', $workflow->transition($approved, 'returned', $this->manager2, 'Rework')->status);

        // Process Owner has neither review nor approve: cannot return.
        $poRecord = $workflow->transition($this->makeRecord('W3-D', 'planning', [], $this->owner), 'submitted', $this->owner);
        $this->assertFalse($workflow->canTransition($poRecord, 'returned', $this->owner));
        try {
            $workflow->transition($poRecord, 'returned', $this->owner, 'Nope');
            $this->fail('Process Owner must not return records.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Permission denied', $e->getMessage());
        }

        // Published and archived records cannot be returned.
        $published = $this->makeRecord('W3-E', 'planning', [], $this->manager);
        $published = $workflow->transition($published, 'submitted', $this->manager);
        $published = $workflow->transition($published, 'reviewed', $this->manager);
        $published = $workflow->transition($published, 'approved', $this->manager2);
        $published = $workflow->transition($published, 'published', $this->manager);
        try {
            $workflow->transition($published, 'returned', $this->manager, 'Too late');
            $this->fail('Published records must not be returned.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Invalid transition', $e->getMessage());
        }
    }

    /** W4 — publish/archive require admin_iso_records_publish; Process Owner is refused. */
    public function testW4PublishArchiveBoundary(): void
    {
        $workflow = $this->workflow();

        // Process Owner cannot publish even after approval.
        $poApproved = $this->makeRecord('W4-PO', 'planning', [], $this->manager);
        $poApproved = $workflow->transition($poApproved, 'submitted', $this->manager);
        $poApproved = $workflow->transition($poApproved, 'reviewed', $this->manager);
        $poApproved = $workflow->transition($poApproved, 'approved', $this->manager2);

        $this->assertFalse($workflow->canTransition($poApproved, 'published', $this->owner));
        try {
            $workflow->transition($poApproved, 'published', $this->owner);
            $this->fail('Process Owner must not publish records.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Permission denied', $e->getMessage());
        }
        $this->assertSame([], $workflow->getAvailableTransitions($poApproved, $this->owner));

        // Quality Manager can publish and archive.
        $published = $workflow->transition($poApproved, 'published', $this->manager);
        $this->assertSame('published', $published->status);
        $this->assertContains('archived', $workflow->getAvailableTransitions($published, $this->manager));

        // Once published, the Process Owner cannot archive either.
        $this->assertFalse($workflow->canTransition($published, 'archived', $this->owner));

        // Admin can archive; archived is terminal.
        $archived = $workflow->transition($published, 'archived', $this->admin);
        $this->assertSame('archived', $archived->status);
        $this->assertSame([], $workflow->getAvailableTransitions($archived, $this->admin));

        // Auditor has no workflow edges at all.
        $draft = $this->makeRecord('W4-AUD', 'planning', [], $this->manager);
        $this->assertSame([], $workflow->getAvailableTransitions($draft, $this->auditor));
        $this->assertFalse($workflow->canTransition($draft, 'submitted', $this->auditor));
    }
}

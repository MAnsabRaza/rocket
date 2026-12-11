<?php

namespace Tests\Feature\M15;

use App\Models\FlinkISO\IsoAuditLog;
use App\Models\FlinkISO\RecordAuditLog;
use App\Repositories\FlinkISO\RecordRepository;
use App\Services\IsoCatalog\WorkflowEngine;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * M15.2 A1-A4 — audit trail completeness, attribution, access control and immutability.
 *
 * The shipped application writes two complementary trails:
 *  - iso_audit_log          — WorkflowEngine, one append-only row per lifecycle transition.
 *  - iso_record_audit_log   — RecordRepository, one row per create/edit/transition action.
 *
 * Verification only: no application, migration or seeder is changed.
 */
class M15AuditTrailTest extends TestCase
{
    use RefreshDatabase;
    use M15SecuritySupport;

    private User $admin;
    private User $manager;
    private User $manager2;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIsoAuthority();
        $this->ensureReferenceTables();
        $this->admin = $this->makeUser(1, 'admin');
        $this->manager = $this->makeUser(2, 'quality_manager');
        $this->manager2 = $this->makeUser(12, 'quality_manager');
        $this->owner = $this->makeUser(10, 'process_owner');
    }

    private function workflow(): WorkflowEngine
    {
        return app(WorkflowEngine::class);
    }

    /**
     * A1 — every lifecycle transition appends exactly one audit entry.
     *
     * Full M11 §9.5 lifecycle: draft → submitted → reviewed → approved → published → archived
     * = 5 transitions, therefore 5 `iso_audit_log` rows and 5 `iso_record_transitions` rows.
     */
    public function testA1EveryTransitionWritesOneAuditEntry(): void
    {
        $record = $this->makeRecord('A1', 'planning', [], $this->manager);
        $workflow = $this->workflow();

        $steps = [
            'submitted' => $this->manager,
            'reviewed' => $this->manager,
            'approved' => $this->manager2,
            'published' => $this->manager,
            'archived' => $this->manager,
        ];

        foreach ($steps as $target => $actor) {
            $record = $workflow->transition($record, $target, $actor);
        }

        $rows = IsoAuditLog::query()
            ->where('auditable_type', $record::class)
            ->where('auditable_id', $record->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(5, $rows, 'Five lifecycle transitions must produce five audit rows.');

        $this->assertSame(
            [
                'record.transition.submitted',
                'record.transition.reviewed',
                'record.transition.approved',
                'record.transition.published',
                'record.transition.archived',
            ],
            $rows->pluck('event')->all(),
            'Audit events must follow the lifecycle order.'
        );

        $this->assertSame(
            ['draft', 'submitted', 'reviewed', 'approved', 'published'],
            $rows->pluck('before_state')->map(fn ($state) => $state['status'] ?? null)->all(),
            'Each audit row must record the state before the transition.'
        );
        $this->assertSame(
            ['submitted', 'reviewed', 'approved', 'published', 'archived'],
            $rows->pluck('after_state')->map(fn ($state) => $state['status'] ?? null)->all(),
            'Each audit row must record the state after the transition.'
        );

        $transitions = DB::table('iso_record_transitions')
            ->where('record_id', $record->id)->orderBy('id')->get();
        $this->assertCount(5, $transitions, 'Five transitions must be journalled in iso_record_transitions.');
        $this->assertSame(
            ['submitted', 'reviewed', 'approved', 'published', 'archived'],
            $transitions->pluck('to_state')->all()
        );
    }

    /** A2 — actor identity, timestamp and approver attribution are recorded, never blank. */
    public function testA2AuditRecordsActorAndTimestamp(): void
    {
        $record = $this->makeRecord('A2', 'planning', [], $this->manager);
        $workflow = $this->workflow();

        $record = $workflow->transition($record, 'submitted', $this->manager);
        $record = $workflow->transition($record, 'reviewed', $this->manager);
        $record = $workflow->transition($record, 'approved', $this->manager2);

        $rows = IsoAuditLog::query()
            ->where('auditable_type', $record::class)
            ->where('auditable_id', $record->id)
            ->orderBy('id')
            ->get();

        $this->assertSame(
            [(int) $this->manager->getAuthIdentifier(), (int) $this->manager->getAuthIdentifier(), (int) $this->manager2->getAuthIdentifier()],
            $rows->pluck('actor_id')->map(fn ($id) => (int) $id)->all(),
            'Each audit row must carry the acting user.'
        );

        foreach ($rows as $row) {
            $this->assertNotNull($row->created_at, 'Audit rows must be timestamped.');
        }

        // Record-level attribution: creator and approver are distinct and persisted.
        $record->refresh();
        $this->assertSame((int) $this->manager->getAuthIdentifier(), (int) $record->common_created_by);
        $this->assertSame((int) $this->manager2->getAuthIdentifier(), (int) $record->common_approved_by);

        $approved = $rows->last();
        $this->assertSame('record.transition.approved', $approved->event);
        $this->assertSame((int) $this->manager2->getAuthIdentifier(), (int) $approved->after_state['common_approved_by']);

        // The RecordRepository trail additionally records the create action for a
        // record created through the real repository (not a hand-written row).
        $createdRecord = app(RecordRepository::class)->create([
            'module_id' => $this->isoModule('planning')->id,
            'standard_id' => \App\Models\IsoCatalogStandard::query()->where('code', 'ISO9001')->value('id'),
            'edition_id' => $this->planningEdition()->id,
            'technical_key' => 'A2-CREATE',
            'common_department' => '1',
            'common_responsible_person' => 1,
            'common_risk_level' => 'critical',
            'record_data' => [
                'plan_quality_objective' => 'A2 objective',
                'common_risk_level' => 'critical',
                'plan_risk_register' => [[
                    'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 2, 'impact' => 2,
                    'risk_score' => 4, 'risk_level' => 'low', 'owner' => 'QA', 'status' => 'open',
                ]],
            ],
        ], $this->manager);

        $created = RecordAuditLog::query()
            ->where('record_id', $createdRecord->id)
            ->where('action', 'created')
            ->first();
        $this->assertNotNull($created, 'RecordRepository::create must write a created audit row.');
        $this->assertSame((int) $this->manager->getAuthIdentifier(), (int) $created->user_id);
        $this->assertSame('draft', $created->new_status);
    }

    /**
     * A3 — the audit log section is defined and granted only to the roles the
     * M11 §9 matrix allows: Admin, Quality Manager and Auditor. Process Owner is denied.
     *
     * Note: the shipped application has no audit-log route/controller/view; this test
     * verifies the permission boundary that any future view must use.
     */
    public function testA3AuditLogIsPermissionGated(): void
    {
        $this->assertTrue(
            DB::table('sections')->where('name', 'admin_iso_audit_log')->exists(),
            'admin_iso_audit_log must be a defined section.'
        );

        foreach (['admin' => $this->admin, 'quality_manager' => $this->manager, 'auditor' => $this->makeUser(3, 'auditor')] as $role => $user) {
            $this->assertTrue($user->hasPermission('admin_iso_audit_log'), "{$role} must hold admin_iso_audit_log.");
            $this->assertTrue($user->can('admin_iso_audit_log'), "{$role} Gate must allow admin_iso_audit_log.");
        }

        $this->assertFalse($this->owner->hasPermission('admin_iso_audit_log'), 'Process Owner must not hold admin_iso_audit_log.');
        $this->assertFalse($this->owner->can('admin_iso_audit_log'), 'Process Owner Gate must deny admin_iso_audit_log.');
    }

    /**
     * A4 — audit rows are append-only: neither Eloquent nor raw SQL may update or
     * delete an existing audit entry.
     */
    public function testA4AuditEntriesAreImmutable(): void
    {
        $record = $this->makeRecord('A4', 'planning', [], $this->manager);
        $this->workflow()->transition($record, 'submitted', $this->manager);

        $log = IsoAuditLog::query()
            ->where('auditable_type', $record::class)
            ->where('auditable_id', $record->id)
            ->firstOrFail();

        $originalEvent = $log->event;

        // 1. Eloquent UPDATE.
        $eloquentUpdateBlocked = false;
        try {
            $log->forceFill(['event' => 'tampered'])->save();
            $eloquentUpdateBlocked = (IsoAuditLog::query()->whereKey($log->id)->value('event') === $originalEvent);
        } catch (\Throwable $e) {
            $eloquentUpdateBlocked = true;
        }

        // 2. Raw SQL UPDATE (proves absence of a database trigger / restrictive grant).
        $rawUpdateBlocked = false;
        try {
            DB::table('iso_audit_log')->where('id', $log->id)->update(['event' => 'raw-tampered']);
            $rawUpdateBlocked = (DB::table('iso_audit_log')->where('id', $log->id)->value('event') === $originalEvent);
        } catch (\Throwable $e) {
            $rawUpdateBlocked = true;
        }

        // 3. Eloquent DELETE.
        $countBefore = IsoAuditLog::query()->count();
        $deleteBlocked = false;
        try {
            IsoAuditLog::query()->whereKey($log->id)->delete();
            $deleteBlocked = (IsoAuditLog::query()->count() === $countBefore);
        } catch (\Throwable $e) {
            $deleteBlocked = true;
        }

        $this->assertTrue(
            $eloquentUpdateBlocked && $rawUpdateBlocked && $deleteBlocked,
            'A4 GAP: iso_audit_log is not immutable ('
            . 'eloquent_update_blocked=' . var_export($eloquentUpdateBlocked, true)
            . ', raw_update_blocked=' . var_export($rawUpdateBlocked, true)
            . ', delete_blocked=' . var_export($deleteBlocked, true)
            . '). The model only sets $guarded = [\'id\']; no guard or DB trigger prevents tampering.'
        );

        // The repository trail must be append-only too.
        $created = app(RecordRepository::class)->create([
            'module_id' => $this->isoModule('planning')->id,
            'standard_id' => \App\Models\IsoCatalogStandard::query()->where('code', 'ISO9001')->value('id'),
            'edition_id' => $this->planningEdition()->id,
            'technical_key' => 'A4-REPO',
            'common_department' => '1',
            'common_responsible_person' => 1,
            'common_risk_level' => 'critical',
            'record_data' => [
                'plan_quality_objective' => 'A4 objective',
                'common_risk_level' => 'critical',
                'plan_risk_register' => [[
                    'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 2, 'impact' => 2,
                    'risk_score' => 4, 'risk_level' => 'low', 'owner' => 'QA', 'status' => 'open',
                ]],
            ],
        ], $this->manager);

        $recordLog = RecordAuditLog::query()
            ->where('record_id', $created->id)
            ->where('action', 'created')
            ->firstOrFail();
        $originalAction = $recordLog->action;

        $recordEloquentBlocked = false;
        try {
            $recordLog->forceFill(['action' => 'tampered'])->save();
            $recordEloquentBlocked = (RecordAuditLog::query()->whereKey($recordLog->id)->value('action') === $originalAction);
        } catch (\Throwable $e) {
            $recordEloquentBlocked = true;
        }

        $recordRawBlocked = false;
        try {
            DB::table('iso_record_audit_log')->where('id', $recordLog->id)->update(['action' => 'raw-tampered']);
            $recordRawBlocked = (DB::table('iso_record_audit_log')->where('id', $recordLog->id)->value('action') === $originalAction);
        } catch (\Throwable $e) {
            $recordRawBlocked = true;
        }

        $recordCountBefore = RecordAuditLog::query()->where('record_id', $created->id)->count();
        $recordDeleteBlocked = false;
        try {
            RecordAuditLog::query()->whereKey($recordLog->id)->delete();
            $recordDeleteBlocked = (RecordAuditLog::query()->where('record_id', $created->id)->count() === $recordCountBefore);
        } catch (\Throwable $e) {
            $recordDeleteBlocked = true;
        }

        $this->assertTrue(
            $recordEloquentBlocked && $recordRawBlocked && $recordDeleteBlocked,
            'A4 GAP: iso_record_audit_log is not immutable ('
            . 'eloquent_update_blocked=' . var_export($recordEloquentBlocked, true)
            . ', raw_update_blocked=' . var_export($recordRawBlocked, true)
            . ', delete_blocked=' . var_export($recordDeleteBlocked, true)
            . ').'
        );
    }
}

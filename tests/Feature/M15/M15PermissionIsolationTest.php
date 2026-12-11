<?php

namespace Tests\Feature\M15;

use App\Models\IsoRecord;
use App\Models\Role;
use App\Models\Section;
use App\Policies\RecordPolicy;
use App\Services\IsoCatalog\RecordScopeService;
use App\Services\IsoCatalog\WorkflowEngine;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * M15.2 I1-I4 — permission isolation and privilege-escalation resistance.
 * Verification only: no grant, role, section or policy is changed.
 */
class M15PermissionIsolationTest extends TestCase
{
    use RefreshDatabase;
    use M15SecuritySupport;

    private User $admin;
    private User $manager;
    private User $auditor;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIsoAuthority();
        $this->ensureReferenceTables();
        $this->admin = $this->makeUser(1, 'admin');
        $this->manager = $this->makeUser(2, 'quality_manager');
        $this->auditor = $this->makeUser(3, 'auditor');
        $this->owner = $this->makeUser(10, 'process_owner');
    }

    /** @return array<int, string> */
    private function visibleKeys(User $user): array
    {
        return app(RecordScopeService::class)
            ->applyScope(IsoRecord::query(), $user)
            ->pluck('technical_key')->all();
    }

    /** I1 — gate decisions are isolated per role_id; a role_name label never grants access. */
    public function testI1GrantsAreIsolatedPerRole(): void
    {
        $allowed = [
            'admin' => ['admin_iso_catalog_manage', 'admin_iso_records_override', 'admin_iso_audit_log'],
            'quality_manager' => ['admin_iso_records_approve', 'admin_iso_overlays_manage', 'admin_iso_audit_log'],
            'auditor' => ['admin_iso_records_list', 'admin_iso_records_export', 'admin_iso_audit_log'],
            'process_owner' => ['admin_iso_records_submit', 'admin_iso_records_manage'],
        ];
        $denied = [
            'admin' => [],
            'quality_manager' => ['admin_iso_records_override', 'admin_iso_catalog_manage'],
            'auditor' => ['admin_iso_records_submit', 'admin_iso_records_approve'],
            'process_owner' => ['admin_iso_records_approve', 'admin_iso_audit_log'],
        ];
        $users = [
            'admin' => $this->admin, 'quality_manager' => $this->manager,
            'auditor' => $this->auditor, 'process_owner' => $this->owner,
        ];

        foreach ($users as $role => $user) {
            foreach ($allowed[$role] as $ability) {
                $this->assertTrue($user->can($ability), "{$role} must hold {$ability}.");
            }
            foreach ($denied[$role] as $ability) {
                $this->assertFalse($user->can($ability), "{$role} must not hold {$ability}.");
            }
        }

        // Revoke one ability from Quality Manager only; other roles must be untouched.
        $qmRole = (int) Role::query()->where('name', 'quality_manager')->value('id');
        $section = (int) Section::query()->where('name', 'admin_iso_records_publish')->value('id');
        DB::table('permissions')->where('role_id', $qmRole)->where('section_id', $section)->delete();

        $this->assertFalse(User::query()->findOrFail($this->manager->id)->can('admin_iso_records_publish'));
        $this->assertTrue(User::query()->findOrFail($this->admin->id)->can('admin_iso_records_publish'));
        $this->assertFalse(User::query()->findOrFail($this->auditor->id)->can('admin_iso_records_publish'));
        $this->assertFalse(User::query()->findOrFail($this->owner->id)->can('admin_iso_records_publish'));

        // role_name is a label, not authority: spoofing it does not borrow Admin's role_id.
        $spoof = User::query()->findOrFail($this->owner->id);
        $spoof->role_name = 'admin';
        $spoof->save();
        $spoof = User::query()->findOrFail($this->owner->id);
        $this->assertFalse($spoof->can('admin_iso_records_override'), 'role_name spoof must not grant the Admin override.');
        $this->assertFalse($spoof->can('admin_iso_catalog_manage'), 'role_name spoof must not grant catalog management.');
    }

    /** I2 — two process owners in different scopes never see or edit each other's records. */
    public function testI2ScopeAssignmentsAreIsolatedPerUser(): void
    {
        $ownerA = $this->makeUser(20, 'process_owner');
        $ownerB = $this->makeUser(21, 'process_owner');
        $ownerNone = $this->makeUser(22, 'process_owner');

        $this->scopeAssign($ownerA, 'department', 'dept_A');
        $this->scopeAssign($ownerB, 'department', 'dept_B');

        $recordA = $this->makeRecord('I2-A', 'planning', ['common_department' => 'dept_A']);
        $recordB = $this->makeRecord('I2-B', 'planning', ['common_department' => 'dept_B']);

        $this->assertSame(['I2-A'], $this->visibleKeys($ownerA));
        $this->assertSame(['I2-B'], $this->visibleKeys($ownerB));
        $this->assertSame([], $this->visibleKeys($ownerNone), 'A process owner without scope sees nothing.');

        $policy = app(RecordPolicy::class);
        $this->assertTrue($policy->view($ownerA, $recordA));
        $this->assertFalse($policy->view($ownerA, $recordB));
        $this->assertTrue($policy->view($ownerB, $recordB));
        $this->assertFalse($policy->view($ownerB, $recordA));

        $this->assertTrue($policy->update($ownerA, $recordA));
        $this->assertFalse($policy->update($ownerA, $recordB));

        // Assignments are per-user rows; A's grant must not leak to B.
        $this->assertSame(1, DB::table('iso_record_scope_assignments')->where('user_id', $ownerA->id)->count());
        $this->assertSame(1, DB::table('iso_record_scope_assignments')->where('user_id', $ownerB->id)->count());
        $this->assertSame(0, DB::table('iso_record_scope_assignments')->where('user_id', $ownerNone->id)->count());

        // Unrestricted roles still see both.
        $this->assertContains('I2-A', $this->visibleKeys($this->admin));
        $this->assertContains('I2-B', $this->visibleKeys($this->admin));
        $this->assertContains('I2-A', $this->visibleKeys($this->manager));
        $this->assertContains('I2-B', $this->visibleKeys($this->manager));
    }

    /** I3 — a valid token is necessary but not sufficient: the role policy also applies. */
    public function testI3ApiTokenAndRoleAreBothRequired(): void
    {
        // 1. Token without the `iso:write` ability is rejected before the controller.
        Sanctum::actingAs($this->admin, ['iso:read']);
        $this->postJson('/api/v1/records', $this->planningApiPayload('I3-NOABIL'))
            ->assertForbidden();

        // 2. Auditor has a write token but cannot create a planning record.
        Sanctum::actingAs($this->auditor, ['iso:write']);
        $this->postJson('/api/v1/records', $this->planningApiPayload('I3-AUDIT'))
            ->assertForbidden();

        // 3. Process Owner outside their assigned department is rejected by the policy.
        $this->scopeAssign($this->owner, 'department', '1');
        Sanctum::actingAs($this->owner, ['iso:write']);
        $this->postJson('/api/v1/records', $this->planningApiPayload('I3-OUT', ['common_department' => '2']))
            ->assertForbidden();

        // 4. Positive control: inside the assigned department the same token succeeds.
        $this->postJson('/api/v1/records', $this->planningApiPayload('I3-IN', ['common_department' => '1']))
            ->assertCreated();

        $this->assertDatabaseHas('iso_records', ['technical_key' => 'I3-IN']);
        $this->assertDatabaseMissing('iso_records', ['technical_key' => 'I3-OUT']);
    }

    /** I4 — escalation attempts through payloads and direct calls are refused. */
    public function testI4PrivilegeEscalationIsBlocked(): void
    {
        // 1. Process Owner cannot approve, even with an override reason.
        $record = $this->makeRecord('I4', 'planning', [], $this->owner);
        $workflow = app(WorkflowEngine::class);
        $this->owner = User::query()->findOrFail($this->owner->id);

        $record = $workflow->transition($record, 'submitted', $this->owner);
        $record = $workflow->transition($record, 'reviewed', $this->manager);
        try {
            $workflow->transition($record, 'approved', $this->owner, null, 'Escalation attempt with reason');
            $this->fail('Process Owner must not approve records.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Permission denied', $e->getMessage());
        }

        // 2. API allow-list drops privilege-bearing fields instead of mass-assigning them.
        $this->scopeAssign($this->owner, 'department', '1');
        Sanctum::actingAs($this->owner, ['iso:write']);
        $response = $this->postJson('/api/v1/records', $this->planningApiPayload('I4-API', [
            'common_department' => '1',
            'common_created_by' => 1,
            'common_approved_by' => 1,
            'role_id' => 1,
            'role_name' => 'admin',
        ]));
        $response->assertCreated();

        $created = IsoRecord::query()->where('technical_key', 'I4-API')->firstOrFail();
        $this->assertSame((int) $this->owner->id, (int) $created->common_created_by, 'Server owns common_created_by.');
        $this->assertNull($created->common_approved_by, 'Client must not set approval fields.');
        $this->assertSame('process_owner', User::query()->findOrFail($this->owner->id)->role_name);
        $this->assertFalse(User::query()->findOrFail($this->owner->id)->can('admin_iso_records_override'));

        // 3. A published record is immutable to ordinary model writes and deletes.
        $this->manager = User::query()->findOrFail($this->manager->id);
        $published = $this->makeRecord('I4-PUB', 'planning', [], $this->manager);
        $published = $workflow->transition($published, 'submitted', $this->manager);
        $published = $workflow->transition($published, 'reviewed', $this->manager);
        $published = $workflow->transition($published, 'approved', $this->makeUser(12, 'quality_manager'));
        $published = $workflow->transition($published, 'published', $this->manager);

        try {
            $published->fill(['record_data' => ['tampered' => true]])->save();
            $this->fail('Published records must reject ordinary model updates.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        try {
            $published->delete();
            $this->fail('Published records must reject deletes.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }
    }
}

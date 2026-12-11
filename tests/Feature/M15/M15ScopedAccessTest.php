<?php

namespace Tests\Feature\M15;

use App\Models\IsoRecord;
use App\Policies\RecordPolicy;
use App\Repositories\FlinkISO\RecordRepository;
use App\Services\IsoCatalog\RecordScopeService;
use App\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * M15.2 S1-S5 — record-level scoping (M11 v1.4.3 §9.6).
 * Admin = all; Quality Manager = all (Option A); Auditor = all read-only;
 * Process Owner = common_department OR common_process assignment.
 */
class M15ScopedAccessTest extends TestCase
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

    /** S1 — department scoping: own department allowed, other department denied. */
    public function testS1ProcessOwnerDepartmentScope(): void
    {
        $this->scopeAssign($this->owner, 'department', 'dept_A');

        $a = $this->makeRecord('S1-A', 'planning', ['common_department' => 'dept_A']);
        $b = $this->makeRecord('S1-B', 'planning', ['common_department' => 'dept_B']);

        $keys = $this->visibleKeys($this->owner);
        $this->assertContains('S1-A', $keys);
        $this->assertNotContains('S1-B', $keys);

        $policy = app(RecordPolicy::class);
        $module = $this->isoModule('planning');

        // View
        $this->assertTrue($policy->view($this->owner, $a));
        $this->assertFalse($policy->view($this->owner, $b));

        // Create / edit only inside own department.
        $this->assertTrue($policy->create($this->owner, $module, ['common_department' => 'dept_A']));
        $this->assertFalse($policy->create($this->owner, $module, ['common_department' => 'dept_B']));
        $this->assertTrue($policy->update($this->owner, $a));
        $this->assertFalse($policy->update($this->owner, $b));

        // Submit own record succeeds; another department's record is not even resolvable in scope.
        $repository = app(RecordRepository::class);
        $this->assertSame('submitted', $repository->submit($a, $this->owner)->status);

        $this->expectException(ModelNotFoundException::class);
        $repository->submit($b, $this->owner);
    }

    /** S2 — process scoping: own process allowed, other process denied. */
    public function testS2ProcessOwnerProcessScope(): void
    {
        $this->scopeAssign($this->owner, 'process', 'process_X');

        $x = $this->makeRecord('S2-X', 'planning', ['common_process' => 'process_X']);
        $y = $this->makeRecord('S2-Y', 'planning', ['common_process' => 'process_Y']);

        $keys = $this->visibleKeys($this->owner);
        $this->assertContains('S2-X', $keys);
        $this->assertNotContains('S2-Y', $keys);

        $policy = app(RecordPolicy::class);
        $this->assertTrue($policy->view($this->owner, $x));
        $this->assertFalse($policy->view($this->owner, $y));
        $this->assertTrue($policy->update($this->owner, $x));
        $this->assertFalse($policy->update($this->owner, $y));
    }

    /** S3 — dual assignment uses OR, not AND. */
    public function testS3ProcessOwnerDualScopeUsesOrLogic(): void
    {
        $this->scopeAssign($this->owner, 'department', 'dept_A');
        $this->scopeAssign($this->owner, 'process', 'process_Y');

        $byDepartment = $this->makeRecord('S3-DEPT', 'planning', ['common_department' => 'dept_A', 'common_process' => 'process_X']);
        $byProcess = $this->makeRecord('S3-PROC', 'planning', ['common_department' => 'dept_B', 'common_process' => 'process_Y']);
        $neither = $this->makeRecord('S3-NONE', 'planning', ['common_department' => 'dept_B', 'common_process' => 'process_X']);

        $keys = $this->visibleKeys($this->owner);
        $this->assertContains('S3-DEPT', $keys, 'Department match alone must open the record (OR).');
        $this->assertContains('S3-PROC', $keys, 'Process match alone must open the record (OR).');
        $this->assertNotContains('S3-NONE', $keys);

        // AND logic would have returned zero rows; the union proves OR.
        $policy = app(RecordPolicy::class);
        $this->assertTrue($policy->view($this->owner, $byDepartment));
        $this->assertTrue($policy->view($this->owner, $byProcess));
        $this->assertFalse($policy->view($this->owner, $neither));
    }

    /** S4 — Quality Manager sees every record regardless of department/process (Option A). */
    public function testS4QualityManagerFullAccess(): void
    {
        $this->makeRecord('S4-A', 'planning', ['common_department' => 'dept_A', 'common_process' => 'process_X']);
        $this->makeRecord('S4-B', 'planning', ['common_department' => 'dept_B', 'common_process' => 'process_Y']);
        $this->makeRecord('S4-C', 'internal_audit', ['common_department' => 'dept_Z']);

        $keys = $this->visibleKeys($this->manager);
        foreach (['S4-A', 'S4-B', 'S4-C'] as $key) {
            $this->assertContains($key, $keys, "Quality Manager must see {$key}");
        }

        $policy = app(RecordPolicy::class);
        $this->assertTrue($policy->create($this->manager, $this->isoModule('planning'), ['common_department' => 'dept_ANY']));
    }

    /** S5 — Auditor sees all records read-only; edit only internal_audit findings. */
    public function testS5AuditorFullReadOnly(): void
    {
        $planning = $this->makeRecord('S5-PLAN', 'planning', ['common_department' => 'dept_A']);
        $audit = $this->makeRecord('S5-AUDIT', 'internal_audit', ['common_department' => 'dept_B']);

        $keys = $this->visibleKeys($this->auditor);
        $this->assertContains('S5-PLAN', $keys);
        $this->assertContains('S5-AUDIT', $keys);

        $policy = app(RecordPolicy::class);
        $this->assertTrue($policy->view($this->auditor, $planning));
        $this->assertTrue($policy->view($this->auditor, $audit));

        // Read-only: no edit outside internal_audit, no create outside internal_audit.
        $this->assertFalse($policy->update($this->auditor, $planning));
        $this->assertTrue($policy->update($this->auditor, $audit));
        $this->assertFalse($policy->create($this->auditor, $this->isoModule('planning'), []));
        $this->assertTrue($policy->create($this->auditor, $this->isoModule('internal_audit'), []));

        // Approve/publish/submit gates stay closed for Auditor.
        foreach (['admin_iso_records_submit', 'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish'] as $gate) {
            $this->assertFalse($this->auditor->can($gate), "Auditor Gate must deny {$gate}");
        }
    }
}

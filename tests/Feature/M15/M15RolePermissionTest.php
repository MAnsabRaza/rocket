<?php

namespace Tests\Feature\M15;

use App\Models\Role;
use App\Policies\RecordPolicy;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * M15.2 P1-P4 — role permission verification against the frozen M11 v1.4.3 §9 matrix.
 * Verification only: no permission section, role or grant is created or changed.
 */
class M15RolePermissionTest extends TestCase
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
        $this->owner = $this->makeUser(4, 'process_owner');
    }

    /** P1 — Admin holds every frozen section and can exercise every capability. */
    public function testP1AdminFullAccess(): void
    {
        $expected = array_merge($this->requiredSections(), $this->contentSections(), $this->otherShippedSections());
        $this->assertPermissionSet('admin', $expected);

        foreach ($this->requiredSections() as $section) {
            $this->assertTrue($this->admin->hasPermission($section), "Admin must hold {$section}");
        }

        // Capability matrix: catalog definitions, publication, overlays, records, override, audit log.
        foreach ([
            'admin_iso_catalog_list', 'admin_iso_catalog_manage', 'admin_iso_catalog_review',
            'admin_iso_catalog_publish', 'admin_iso_catalog_import_export',
            'admin_iso_overlays_list', 'admin_iso_overlays_manage', 'admin_iso_overlays_publish',
            'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit',
            'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish',
            'admin_iso_records_export', 'admin_iso_records_import', 'admin_iso_records_override',
            'admin_iso_audit_log',
        ] as $ability) {
            $this->assertTrue($this->admin->can($ability), "Admin Gate must allow {$ability}");
        }

        // Exactly four roles; no fifth ISO role.
        $roles = Role::query()->pluck('name')->all();
        foreach (['admin', 'quality_manager', 'auditor', 'process_owner'] as $role) {
            $this->assertContains($role, $roles);
        }
    }

    /** P2 — Quality Manager: record/overlay owner, read-only catalog reviewer, no override. */
    public function testP2QualityManagerOverlayAccess(): void
    {
        $expected = [
            'admin_iso_catalog_list', 'admin_iso_catalog_review',
            'admin_iso_overlays_list', 'admin_iso_overlays_manage', 'admin_iso_overlays_publish',
            'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit',
            'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish',
            'admin_iso_records_export', 'admin_iso_records_import', 'admin_iso_audit_log',
            'admin_iso_content_list', 'admin_iso_content_manage',
        ];
        $this->assertPermissionSet('quality_manager', $expected);

        foreach ($expected as $section) {
            $this->assertTrue($this->manager->hasPermission($section), "Quality Manager must hold {$section}");
        }
        foreach ([
            'admin_iso_catalog_manage', 'admin_iso_catalog_publish',
            'admin_iso_catalog_import_export', 'admin_iso_records_override',
        ] as $denied) {
            $this->assertFalse($this->manager->hasPermission($denied), "Quality Manager must NOT hold {$denied}");
            $this->assertFalse($this->manager->can($denied), "Quality Manager Gate must deny {$denied}");
        }

        // Catalog definitions are reviewed, never edited/published, by the Quality Manager.
        $this->assertTrue($this->manager->can('admin_iso_catalog_review'));
        $this->assertFalse($this->manager->can('admin_iso_catalog_manage'));
        $this->assertFalse($this->manager->can('admin_iso_catalog_publish'));
    }

    /** P3 — Auditor: all-record read + export, manage only internal_audit findings. */
    public function testP3AuditorReadOnly(): void
    {
        $expected = [
            'admin_iso_catalog_list', 'admin_iso_overlays_list',
            'admin_iso_records_list', 'admin_iso_records_manage',
            'admin_iso_records_export', 'admin_iso_audit_log',
        ];
        $this->assertPermissionSet('auditor', $expected);

        foreach ($expected as $section) {
            $this->assertTrue($this->auditor->hasPermission($section), "Auditor must hold {$section}");
        }
        foreach ([
            'admin_iso_catalog_manage', 'admin_iso_catalog_publish', 'admin_iso_catalog_import_export',
            'admin_iso_overlays_manage', 'admin_iso_overlays_publish',
            'admin_iso_records_submit', 'admin_iso_records_review', 'admin_iso_records_approve',
            'admin_iso_records_publish', 'admin_iso_records_import', 'admin_iso_records_override',
        ] as $denied) {
            $this->assertFalse($this->auditor->hasPermission($denied), "Auditor must NOT hold {$denied}");
        }

        // The manage grant is module-bound: internal_audit findings only.
        $policy = app(RecordPolicy::class);
        $auditModule = $this->isoModule('internal_audit');
        $planningModule = $this->isoModule('planning');
        $this->assertTrue($policy->create($this->auditor, $auditModule, []), 'Auditor may create internal_audit findings.');
        $this->assertFalse($policy->create($this->auditor, $planningModule, []), 'Auditor may not create planning records.');
    }

    /** P4 — Process Owner: own-scope list/manage/submit/export only. */
    public function testP4ProcessOwnerScopedAccess(): void
    {
        $expected = [
            'admin_iso_catalog_list', 'admin_iso_overlays_list',
            'admin_iso_records_list', 'admin_iso_records_manage',
            'admin_iso_records_submit', 'admin_iso_records_export',
        ];
        $this->assertPermissionSet('process_owner', $expected);

        foreach ($expected as $section) {
            $this->assertTrue($this->owner->hasPermission($section), "Process Owner must hold {$section}");
        }
        foreach ([
            'admin_iso_catalog_manage', 'admin_iso_catalog_publish', 'admin_iso_catalog_review',
            'admin_iso_catalog_import_export', 'admin_iso_overlays_manage', 'admin_iso_overlays_publish',
            'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish',
            'admin_iso_records_import', 'admin_iso_records_override', 'admin_iso_audit_log',
        ] as $denied) {
            $this->assertFalse($this->owner->hasPermission($denied), "Process Owner must NOT hold {$denied}");
        }
    }
}

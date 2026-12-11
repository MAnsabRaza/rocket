<?php

namespace Database\Seeders\FlinkISO\Auth;

use App\Models\Permission;
use App\Models\Section;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

/** M11 ISO section permissions. Existing overlay/content sections are reused by name. */
class PermissionSeeder extends Seeder
{
    private const GROUPS = [
        'admin_iso_catalog' => [
            'admin_iso_catalog_list' => 'View ISO catalog definitions',
            'admin_iso_catalog_manage' => 'Create and edit ISO catalog definitions',
            'admin_iso_catalog_review' => 'Review ISO catalog drafts',
            'admin_iso_catalog_publish' => 'Publish and retire ISO catalog versions',
            'admin_iso_catalog_import_export' => 'Import and export ISO catalog definitions',
            'admin_iso_catalog_migrate' => 'Run legacy data migration utilities (classification, dry-run, backup, rollback)',
        ],
        'admin_iso_records' => [
            'admin_iso_records_list' => 'View ISO records', 'admin_iso_records_manage' => 'Create and edit ISO records',
            'admin_iso_records_submit' => 'Submit ISO records', 'admin_iso_records_review' => 'Review ISO records',
            'admin_iso_records_approve' => 'Approve ISO records', 'admin_iso_records_publish' => 'Publish and archive ISO records',
            'admin_iso_records_export' => 'Export ISO records', 'admin_iso_records_import' => 'Import ISO records',
                // M11 VR-027 requires an explicit, auditable admin override for self-approval.
                'admin_iso_records_approve_override' => 'Override self-approval separation of duties',
                'admin_iso_records_rollback' => 'Restore a historical record snapshot as a new draft',
        ],
    ];

    public function run(): void
    {
        foreach (self::GROUPS as $parentName => $children) {
            $parent = Section::updateOrCreate(['name' => $parentName], ['caption' => ucwords(str_replace('_', ' ', $parentName)), 'type' => 'admin']);
            foreach ($children as $name => $caption) Section::updateOrCreate(['name' => $name], ['section_group_id' => $parent->id, 'caption' => $caption, 'type' => 'admin']);
        }
        $existingGroups = [
            'admin_iso_overlays' => [
                'admin_iso_overlays_list' => 'ISO Overlays List', 'admin_iso_overlays_manage' => 'Manage ISO Overlays', 'admin_iso_overlays_publish' => 'Publish ISO Overlays',
            ],
            'admin_iso_content' => [
                'admin_iso_content_list' => 'ISO Content Library List', 'admin_iso_content_manage' => 'Manage ISO Content Library',
            ],
            'admin_iso_audit' => ['admin_iso_audit_log' => 'View ISO audit logs'],
        ];
        foreach ($existingGroups as $parentName => $children) {
            $parent = Section::firstOrCreate(['name' => $parentName], ['caption' => ucwords(str_replace('_', ' ', $parentName)), 'type' => 'admin']);
            foreach ($children as $name => $caption) Section::updateOrCreate(['name' => $name], ['section_group_id' => $parent->id, 'caption' => $caption, 'type' => 'admin']);
        }
        $admin = \App\Models\Role::where('name', 'admin')->first();
        if ($admin) foreach (Section::whereIn('name', $this->permissionNames())->get() as $section) {
            Permission::updateOrCreate(['role_id' => $admin->id, 'section_id' => $section->id], ['allow' => true]);
        }
        Cache::forget('sections');
    }

    public static function names(): array
    {
        return [
            'admin_iso_catalog_list', 'admin_iso_catalog_manage', 'admin_iso_catalog_review', 'admin_iso_catalog_publish', 'admin_iso_catalog_import_export', 'admin_iso_catalog_migrate',
            'admin_iso_overlays_list', 'admin_iso_overlays_manage', 'admin_iso_overlays_publish',
            'admin_iso_content_list', 'admin_iso_content_manage',
            'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit', 'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_approve_override', 'admin_iso_records_rollback', 'admin_iso_records_publish', 'admin_iso_records_export', 'admin_iso_records_import',
            'admin_iso_audit_log',
        ];
    }

    private function permissionNames(): array { return self::names(); }
}

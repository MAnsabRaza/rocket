<?php

namespace Database\Seeders\FlinkISO\Auth;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Section;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;

/** Reconciles only ISO permissions, leaving all unrelated Rocket LMS permissions untouched. */
class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $admin = Role::where('name', 'admin')->first();
        $qm = Role::where('name', 'quality_manager')->first();
        $auditor = Role::where('name', 'auditor')->first();
        $owner = Role::where('name', 'process_owner')->first();
        if (!$qm || !$auditor || !$owner) throw new \RuntimeException('Run the FlinkISO RoleSeeder before RolePermissionSeeder.');

        $all = PermissionSeeder::names();
        $grants = [
            'quality_manager' => [
                'admin_iso_catalog_list', 'admin_iso_catalog_review', 'admin_iso_overlays_list', 'admin_iso_overlays_manage', 'admin_iso_overlays_publish',
                'admin_iso_content_list', 'admin_iso_content_manage', 'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit',
                'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish', 'admin_iso_records_export', 'admin_iso_records_import', 'admin_iso_audit_log',
            ],
            'auditor' => [
                'admin_iso_catalog_list', 'admin_iso_overlays_list', 'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_export', 'admin_iso_audit_log',
            ],
            'process_owner' => [
                'admin_iso_catalog_list', 'admin_iso_overlays_list', 'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit', 'admin_iso_records_export',
            ],
        ];
        foreach ([$qm, $auditor, $owner] as $role) {
            $allowed = $grants[$role->name];
            foreach (Section::whereIn('name', $all)->get() as $section) {
                Permission::updateOrCreate(['role_id' => $role->id, 'section_id' => $section->id], ['allow' => in_array($section->name, $allowed, true)]);
            }
        }
        if ($admin) foreach (Section::whereIn('name', $all)->get() as $section) {
            Permission::updateOrCreate(['role_id' => $admin->id, 'section_id' => $section->id], ['allow' => true]);
        }
        Cache::forget('sections');
    }
}

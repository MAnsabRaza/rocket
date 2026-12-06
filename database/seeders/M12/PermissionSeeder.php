<?php

namespace Database\Seeders\M12;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Section;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * M12.4 workflow permissions. Additive. No role name is hardcoded in controllers
 * or Blade; these gates are `User::hasPermission` + Laravel Gate names.
 *
 * Conflict note: M12.1-12.3 shipped `admin_iso_records_approve_override`.
 * M12.4 adds `admin_iso_records_override` per this milestone; the old section
 * is left untouched. `WorkflowEngine` uses `admin_iso_records_override`.
 */
class PermissionSeeder extends Seeder
{
    public const PERMISSIONS = [
        'admin_iso_records_submit' => 'Submit ISO records',
        'admin_iso_records_review' => 'Review ISO records',
        'admin_iso_records_approve' => 'Approve ISO records',
        'admin_iso_records_publish' => 'Publish and archive ISO records',
        'admin_iso_records_override' => 'Override VR-027 separation of duties (Admin only)',
    ];

    public function run(): void
    {
        $parent = Section::updateOrCreate(['name' => 'admin_iso_records'], ['caption' => 'Admin ISO Records', 'type' => 'admin']);
        foreach (self::PERMISSIONS as $name => $caption) Section::updateOrCreate(['name' => $name], ['section_group_id' => $parent->id, 'caption' => $caption, 'type' => 'admin']);

        $names = array_keys(self::PERMISSIONS);
        // Admin: all. Quality Manager: submit/review/approve/publish NOT override. Auditor: none. Process Owner: submit only.
        $admin = Role::where('name', 'admin')->first();
        $qualityManager = Role::where('name', 'quality_manager')->first();
        $auditor = Role::where('name', 'auditor')->first();
        $owner = Role::where('name', 'process_owner')->first();

        foreach (Section::whereIn('name', $names)->get() as $section) {
            if ($admin) Permission::updateOrCreate(['role_id' => $admin->id, 'section_id' => $section->id], ['allow' => true]);
            if ($qualityManager) {
                $allow = in_array($section->name, ['admin_iso_records_submit', 'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish'], true);
                // Quality Manager NOT override.
                Permission::updateOrCreate(['role_id' => $qualityManager->id, 'section_id' => $section->id], ['allow' => $allow]);
            }
            if ($auditor) Permission::updateOrCreate(['role_id' => $auditor->id, 'section_id' => $section->id], ['allow' => false]); // read-only
            if ($owner) Permission::updateOrCreate(['role_id' => $owner->id, 'section_id' => $section->id], ['allow' => $section->name === 'admin_iso_records_submit']);
        }

        // Gate definitions. Can't rely on AuthServiceProvider boot having run after seeding.
        foreach ($names as $name) Gate::define($name, fn ($user) => $user->hasPermission($name));

        Cache::forget('sections');
    }
}

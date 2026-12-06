<?php

namespace Database\Seeders\FlinkISO\Auth;

use App\Models\Role;
use App\Models\Translation\RoleTranslation;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'quality_manager' => 'Quality Manager',
            'auditor' => 'Auditor',
            'process_owner' => 'Process Owner',
        ] as $slug => $caption) {
            $role = Role::updateOrCreate(['name' => $slug], ['is_admin' => false, 'created_at' => time()]);
            // Add English only. Existing Greek translation keys/rows are never changed.
            RoleTranslation::updateOrCreate(['role_id' => $role->id, 'locale' => 'en'], ['caption' => $caption]);
        }
    }
}

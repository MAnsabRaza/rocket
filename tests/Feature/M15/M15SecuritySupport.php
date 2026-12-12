<?php

namespace Tests\Feature\M15;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoRecord;
use App\Models\Role;
use App\Models\Section;
use App\User;
use Database\Seeders\FlinkISO\Auth\PermissionSeeder as IsoPermissionSeeder;
use Database\Seeders\FlinkISO\Auth\RolePermissionSeeder;
use Database\Seeders\FlinkISO\Auth\RoleSeeder;
use Database\Seeders\M12\M12CatalogSeeder;
use Database\Seeders\M12\PermissionSeeder as M12PermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Shared, test-only setup for the M15.2 permission/security verification suites.
 *
 * Seeds the shipped M11 permission structure onto the isolated testing database and registers the
 * same Gate definitions the application registers in AuthServiceProvider. No
 * application, seeder or permission definition is changed.
 */
trait M15SecuritySupport
{
    /** The frozen 14 ISO sections + admin_iso_records_override (18 in total incl. overlays). */
    protected function requiredSections(): array
    {
        return [
        'admin_iso_catalog_list', 'admin_iso_catalog_manage', 'admin_iso_catalog_review',
        'admin_iso_catalog_publish', 'admin_iso_catalog_import_export',
        'admin_iso_overlays_list', 'admin_iso_overlays_manage', 'admin_iso_overlays_publish',
        'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit',
        'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish',
        'admin_iso_records_export', 'admin_iso_records_import', 'admin_iso_records_override',
        'admin_iso_audit_log',
        ];
    }

    /** Existing content sections reused by the M11 matrix (documented unchanged). */
    protected function contentSections(): array
    {
        return ['admin_iso_content_list', 'admin_iso_content_manage'];
    }

    /** Shipped-but-outside-the-18 sections (catalog migrate, record rollback, legacy approve override). */
    protected function otherShippedSections(): array
    {
        return ['admin_iso_catalog_migrate', 'admin_iso_records_rollback', 'admin_iso_records_approve_override'];
    }

    private array $m15Modules = [];

    protected function seedIsoAuthority(): void
    {
        app(Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);

        app(RoleSeeder::class)->run();
        Role::query()->firstOrCreate(['name' => 'admin'], ['is_admin' => true, 'created_at' => time()]);

        app(IsoPermissionSeeder::class)->run();
        app(RolePermissionSeeder::class)->run();
        app(M12PermissionSeeder::class)->run();

        Cache::forget('sections');

        // Same definition as AuthServiceProvider::boot(), which runs before tests seed rows.
        foreach (Section::query()->pluck('name') as $name) {
            Gate::define($name, fn (User $user) => $user->hasPermission($name));
        }
    }

    protected function roleId(string $role): int
    {
        $id = Role::query()->where('name', $role)->value('id');
        $this->assertNotNull($id, "Role {$role} must exist.");

        return (int) $id;
    }

    protected function makeUser(int $id, string $role, array $extra = []): User
    {
        User::query()->whereKey($id)->delete();

        return User::forceCreate(array_merge([
            'id' => $id,
            'full_name' => ucfirst(str_replace('_', ' ', $role)) . ' ' . $id,
            'role_name' => $role,
            'role_id' => $this->roleId($role),
            'email' => "m15-2-{$role}-{$id}@example.test",
            'password' => 'x',
            'status' => 'active',
            'created_at' => time(),
        ], $extra));
    }

    protected function isoModule(string $key): IsoCatalogModule
    {
        if (!isset($this->m15Modules[$key])) {
            $this->m15Modules[$key] = IsoCatalogModule::query()->where('technical_key', $key)->firstOrFail();
        }

        return $this->m15Modules[$key];
    }

    protected function makeRecord(string $key, string $moduleKey = 'planning', array $attributes = [], ?User $creator = null): IsoRecord
    {
        $standard = IsoCatalogStandard::query()->where('code', 'ISO9001')->firstOrFail();
        $edition = IsoCatalogEdition::query()
            ->where('standard_id', $standard->id)->where('version_year', 2026)->firstOrFail();

        return IsoRecord::create(array_merge([
            'technical_key' => $key,
            'module_id' => $this->isoModule($moduleKey)->id,
            'standard_id' => $standard->id,
            'edition_id' => $edition->id,
            'status' => 'draft',
            'common_status' => 'draft',
            'record_data' => [],
            'common_created_by' => $creator?->getAuthIdentifier() ?? 1,
            'common_version' => '1',
            'common_created_date' => now(),
            'organisation_id' => null,
        ], $attributes));
    }

    /** @return array<int, string> */
    protected function grantedSections(string $role): array
    {
        $names = DB::table('permissions')
            ->join('roles', 'roles.id', '=', 'permissions.role_id')
            ->join('sections', 'sections.id', '=', 'permissions.section_id')
            ->where('roles.name', $role)
            ->where('permissions.allow', true)
            ->where('sections.name', 'like', 'admin_iso_%')
            ->pluck('sections.name')
            ->map(fn ($name) => (string) $name)
            ->all();

        sort($names);

        return array_values(array_unique($names));
    }

    protected function assertPermissionSet(string $role, array $expected): void
    {
        $expected = array_values(array_unique($expected));
        sort($expected);
        $this->assertSame($expected, $this->grantedSections($role), "Exact ISO permission set for {$role}.");
    }

    protected function scopeAssign(User $user, string $type, string $ref): void
    {
        DB::table('iso_record_scope_assignments')->insertOrIgnore([
            'user_id' => $user->getAuthIdentifier(),
            'scope_type' => $type,
            'scope_ref' => $ref,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** ISO9001 2026 edition used by the M12 catalog seeder. */
    protected function planningEdition(): IsoCatalogEdition
    {
        $standard = IsoCatalogStandard::query()->where('code', 'ISO9001')->firstOrFail();

        return IsoCatalogEdition::query()
            ->where('standard_id', $standard->id)
            ->where('version_year', 2026)
            ->firstOrFail();
    }

    /** A complete, valid planning-module REST payload for permission tests. */
    protected function planningApiPayload(string $key, array $common = [], array $recordData = []): array
    {
        $module = $this->isoModule('planning');

        return array_merge([
            'module_id' => $module->id,
            'standard_id' => IsoCatalogStandard::query()->where('code', 'ISO9001')->value('id'),
            'edition_id' => $this->planningEdition()->id,
            'technical_key' => $key,
            'common_responsible_person' => 1,
            'common_department' => '1',
            'common_risk_level' => 'critical',
            'record_data' => array_merge([
                'plan_quality_objective' => 'Objective ' . $key,
                'common_risk_level' => 'critical',
                'plan_risk_register' => [[
                    'risk_id' => 'R1', 'description' => 'Risk', 'likelihood' => 2, 'impact' => 2,
                    'risk_score' => 4, 'risk_level' => 'low', 'owner' => 'QA', 'status' => 'open',
                ]],
            ], $recordData),
        ], $common);
    }

    /** The M12 test schema does not ship the legacy reference tables; create them for VR-026 relation rows. */
    protected function ensureReferenceTables(): void
    {
        foreach (['departments', 'processes'] as $table) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($table)) {
                \Illuminate\Support\Facades\Schema::create($table, function ($t): void {
                    $t->increments('id');
                    $t->string('name')->nullable();
                    $t->boolean('is_active')->default(true);
                    $t->timestamp('deleted_at')->nullable();
                });
            }
            DB::table($table)->insertOrIgnore([
                ['id' => 1, 'name' => 'Reference 1', 'is_active' => 1],
                ['id' => 2, 'name' => 'Reference 2', 'is_active' => 1],
            ]);
        }
    }
}

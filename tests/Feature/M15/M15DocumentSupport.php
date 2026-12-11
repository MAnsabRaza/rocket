<?php

namespace Tests\Feature\M15;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoRecord;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Shared, test-only helpers for the M15.3 round-trip, PDF and multi-language
 * verification suites. Nothing in app/, database/ or lang/ is changed.
 */
trait M15DocumentSupport
{
    /** @var array<string, IsoCatalogModule> */
    private array $m153Modules = [];

    protected function seedM153Catalog(): void
    {
        app(Kernel::class)->call('db:seed', ['--class' => M12CatalogSeeder::class]);
    }

    protected function m153Admin(): User
    {
        User::query()->whereKey(1)->orWhere('email', 'm15-3-admin@example.test')->delete();

        return User::forceCreate([
            'id' => 1,
            'full_name' => 'M15.3 Admin',
            'role_name' => 'admin',
            'role_id' => 1,
            'email' => 'm15-3-admin@example.test',
            'password' => 'x',
            'status' => 'active',
            'created_at' => time(),
        ]);
    }

    /** Gates the shipped routes/controllers/report services actually check. */
    protected function grantM153Gates(?User $admin = null): void
    {
        $id = (int) ($admin?->getAuthIdentifier() ?? 1);
        foreach ([
            'admin_iso_catalog_list', 'admin_iso_catalog_manage', 'admin_iso_catalog_review',
            'admin_iso_catalog_publish', 'admin_iso_catalog_import_export',
            'admin_iso_records_list', 'admin_iso_records_manage', 'admin_iso_records_submit',
            'admin_iso_records_review', 'admin_iso_records_approve', 'admin_iso_records_publish',
            'admin_iso_records_import', 'admin_iso_records_export', 'admin_iso_records_override',
            'admin_iso_audit_log',
        ] as $gate) {
            Gate::define($gate, fn (User $user) => (int) $user->getAuthIdentifier() === $id);
        }
    }

    protected function m153Standard(): IsoCatalogStandard
    {
        return IsoCatalogStandard::query()->where('code', 'ISO9001')->firstOrFail();
    }

    protected function m153Edition(?IsoCatalogStandard $standard = null): IsoCatalogEdition
    {
        $standard ??= $this->m153Standard();

        return IsoCatalogEdition::query()
            ->where('standard_id', $standard->id)
            ->where('version_year', 2026)
            ->firstOrFail();
    }

    protected function m153Module(string $key): IsoCatalogModule
    {
        if (!isset($this->m153Modules[$key])) {
            $this->m153Modules[$key] = IsoCatalogModule::query()->where('technical_key', $key)->firstOrFail();
        }

        return $this->m153Modules[$key];
    }

    /**
     * Create a record directly through the additive IsoRecord model (the same
     * model the shipped report services query).
     */
    protected function m153Record(string $moduleKey, string $key, array $data = [], array $attributes = []): IsoRecord
    {
        $standard = $this->m153Standard();
        $edition = $this->m153Edition($standard);

        $mapped = [];
        foreach ([
            'common_risk_level', 'common_department', 'common_process', 'common_responsible_person',
            'common_due_date', 'common_version', 'common_approved_by', 'common_approval_date',
            'status', 'common_status',
        ] as $attribute) {
            if (array_key_exists($attribute, $data)) {
                $mapped[$attribute] = $data[$attribute];
                unset($data[$attribute]);
            }
        }

        return IsoRecord::create(array_merge([
            'technical_key' => $key . '-' . substr(uniqid('', true), -8),
            'module_id' => $this->m153Module($moduleKey)->id,
            'standard_id' => $standard->id,
            'edition_id' => $edition->id,
            'status' => 'draft',
            'common_status' => 'draft',
            'record_data' => $data,
            'common_created_by' => 1,
            'common_version' => '1',
            'common_created_date' => now(),
        ], $mapped, $attributes));
    }

    protected function configureM153Branding(): string
    {
        $dir = storage_path('app/m15_3_testing');
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create the M15.3 test directory.');
        }
        $logo = $dir . '/logo.png';
        file_put_contents($logo, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nH0AAAAASUVORK5CYII='
        ));

        config([
            'flinkiso_branding.organization_name' => 'FlinkISO M15.3 Organisation',
            'flinkiso_branding.organization_address' => '10 Audit Avenue, Athens',
            'flinkiso_branding.organization_contact' => 'qa-m15-3@example.test',
            'flinkiso_branding.logo_path' => $logo,
            'flinkiso_branding.primary_color' => '#0B5FFF',
            'flinkiso_branding.secondary_color' => '#6C757D',
            'flinkiso_branding.confidentiality_label' => 'Confidential',
        ]);

        return $logo;
    }

    protected function m153TmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/m15-3-' . uniqid('', true);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        return $dir;
    }

    protected function m153CleanTmp(?string $dir): void
    {
        if ($dir === null || !is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** Minimal departments/processes reference rows required by VR-026 relation checks. */
    protected function ensureM153ReferenceTables(): void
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

    /** @return array<int, array<string, mixed>> */
    protected function m153FieldRows(): array
    {
        return DB::table('iso_catalog_fields')
            ->orderBy('technical_key')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * Remove the fields that FK-sensitive catalog/dependency tables reference.
     * Used only inside a test transaction so RefreshDatabase rolls it back.
     */
    protected function m153DeleteAllFields(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ([
            'iso_catalog_field_clauses', 'iso_catalog_field_editions', 'iso_catalog_field_rules',
            'iso_catalog_field_dependencies', 'iso_catalog_dependencies',
            'iso_catalog_record_field_values', 'iso_catalog_record_attachments',
            'iso_catalog_field_translations',
        ] as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
        DB::table('iso_catalog_fields')->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}

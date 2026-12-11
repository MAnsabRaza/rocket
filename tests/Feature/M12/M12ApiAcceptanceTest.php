<?php

namespace Tests\Feature\M12;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Section;
use App\Services\IsoCatalog\ValidationEngine;
use App\User;
use Database\Seeders\M12\M12CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Acceptance checks for the public REST API record write endpoints. */
class M12ApiAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private IsoCatalogModule $module;
    private IsoCatalogStandard $standard;
    private IsoCatalogEdition $edition;

    /**
     * Create the test-only `departments`/`processes` reference tables after
     * `migrate:fresh` but before the per-test transaction, so relation
     * validation (VR-026) has a target without leaking rows across tests.
     */
    protected function refreshTestDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());
            $this->app[Kernel::class]->setArtisan(null);
            RefreshDatabaseState::$migrated = true;
        }

        foreach (['departments', 'processes'] as $table) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, function ($t) { $t->increments('id'); $t->string('name')->nullable(); $t->boolean('is_active')->default(true); $t->timestamp('deleted_at')->nullable(); });
            }
        }

        $this->beginDatabaseTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        $this->artisan('db:seed', ['--class' => M12CatalogSeeder::class]);
        $this->module = IsoCatalogModule::where('technical_key', 'planning')->firstOrFail();
        $this->standard = IsoCatalogStandard::where('code', 'ISO9001')->firstOrFail();
        $this->edition = IsoCatalogEdition::where('standard_id', $this->standard->id)->where('version_year', 2026)->firstOrFail();

        $role = Role::firstOrCreate(['name' => 'admin'], ['caption' => 'Admin', 'created_at' => time()]);
        $this->actor = User::forceCreate([
            'full_name' => 'M12 API Acceptance', 'role_name' => 'admin', 'role_id' => $role->id,
            'email' => 'm12-api-acceptance@example.test', 'password' => 'x', 'status' => 'active', 'created_at' => time(),
        ]);
        foreach (\Database\Seeders\FlinkISO\Auth\PermissionSeeder::names() as $name) {
            $section = Section::firstOrCreate(['name' => $name], ['caption' => $name, 'type' => 'admin']);
            Permission::updateOrCreate(['role_id' => $role->id, 'section_id' => $section->id], ['allow' => true]);
            Gate::define($name, fn ($user) => $user->hasPermission($name));
        }
        Cache::forget('sections');
        $this->actor->unsetRelation('role');
        if (Schema::hasTable('departments')) {
            DB::table('departments')->insertOrIgnore([
                ['id' => 1, 'name' => 'M12 API Reference', 'is_active' => 1],
            ]);
        }
        Sanctum::actingAs($this->actor, ['iso:write']);
        $this->assertSame(ValidationEngine::class, get_class(app(ValidationEngine::class)));
    }

    public function testPostRejectsCalculatedRiskScoreMismatchWith422(): void
    {
        $response = $this->postJson('/api/v1/records', $this->payload($this->risk(4, 5, 19)));
        $response->assertStatus(422)->assertJsonPath('success', false);
    }

    public function testPatchRejectsCalculatedRiskScoreMismatchWith422(): void
    {
        $record = $this->createRecord();
        $response = $this->patchJson('/api/v1/records/' . $record->id, [
            'record_data' => ['plan_risk_register' => [$this->risk(4, 5, 19)]],
        ]);
        $response->assertStatus(422)->assertJsonPath('success', false);
    }

    public function testPostPersistsValidRecordThroughStandardValidationEngine(): void
    {
        $response = $this->postJson('/api/v1/records', $this->payload($this->risk(4, 5, 20)));
        $response->assertCreated()->assertJsonPath('success', true);
        $this->assertDatabaseHas('iso_records', ['id' => $response->json('data.id'), 'status' => 'draft']);
    }

    public function testPatchPersistsValidRecordThroughStandardValidationEngine(): void
    {
        $record = $this->createRecord();
        $response = $this->patchJson('/api/v1/records/' . $record->id, [
            'record_data' => $this->recordData($this->risk(3, 4, 12)),
        ]);
        $response->assertOk()->assertJsonPath('success', true);
        $record->refresh();
        $this->assertSame(12, $record->record_data['plan_risk_register'][0]['risk_score']);
    }

    private function createRecord(): Record
    {
        $response = $this->postJson('/api/v1/records', $this->payload($this->risk(4, 5, 20)));
        $response->assertCreated();
        return Record::findOrFail($response->json('data.id'));
    }

    private function payload(array $risk): array
    {
        return [
            'module_id' => $this->module->id,
            'standard_id' => $this->standard->id,
            'edition_id' => $this->edition->id,
            'technical_key' => 'M12-API-' . uniqid(),
            'common_department' => '1',
            'common_responsible_person' => $this->actor->id,
            'common_risk_level' => 'critical',
            'record_data' => $this->recordData($risk),
        ];
    }

    /** A complete planning-module record payload, including the always-required objective. */
    private function recordData(array $risk): array
    {
        return [
            'plan_quality_objective' => 'M12 API acceptance objective',
            'common_risk_level' => 'critical',
            'plan_risk_register' => [$risk],
        ];
    }

    private function risk(int $likelihood, int $impact, $score): array
    {
        $score = (int) $score;
        $level = $score <= 4 ? 'low' : ($score <= 9 ? 'medium' : ($score <= 15 ? 'high' : 'critical'));

        return [
            'risk_id' => 'R-API-1', 'description' => 'API acceptance risk',
            'likelihood' => $likelihood, 'impact' => $impact, 'risk_score' => $score,
            'risk_level' => $level, 'owner' => 'QA', 'status' => 'open',
        ];
    }
}

<?php

namespace Tests\Feature\M12;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogVersion;
use App\Models\Role;
use App\Services\FlinkISO\DynamicForm\CatalogSchemaService;
use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use App\User;
use Database\Seeders\FlinkISO\Auth\PermissionSeeder as AuthPermissionSeeder;
use Database\Seeders\FlinkISO\Auth\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * M12.8 R7: a brand new ISO standard (ISO 22301:2019) can be added through
 * the admin UI only, without touching any application code or seed file.
 */
class M12ExtensibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $secondAdmin;
    private User $qualityManager;
    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([\App\Http\Middleware\SessionValidity::class]);

        // Render JSON status codes instead of Rocket's HTML error page.
        $this->app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class($this->app) extends \App\Exceptions\Handler {
            public function render($request, \Throwable $e)
            {
                if ($request->expectsJson()) {
                    if ($e instanceof \Illuminate\Validation\ValidationException) {
                        return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], $e->status ?? 422);
                    }
                    if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
                        return response()->json(['message' => $e->getMessage()], 403);
                    }
                    if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                        return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
                    }
                }

                return parent::render($request, $e);
            }
        });

        $this->seedAuthMatrix();
        $this->admin = $this->makeUser('admin');
        $this->secondAdmin = $this->makeUser('admin');
        $this->qualityManager = $this->makeUser('quality_manager');
    }

    public function testIso22301IsAddedThroughTheAdminSurfaceOnly(): void
    {
        $this->actingAs($this->admin);

        // 1. Standard and edition.
        $standardId = $this->postJson(route('iso-catalog.admin.standards.store'), [
            'code' => 'ISO22301',
            'title' => 'Security and resilience — Business continuity management systems — Requirements',
            'is_active' => true,
        ])->assertCreated()->json('data.id');

        $editionId = $this->postJson(route('iso-catalog.admin.editions.store'), [
            'standard_id' => $standardId,
            'version_year' => 2019,
            'published_date' => '2019-10-01',
            'status' => 'active',
        ])->assertCreated()->json('data.id');

        // 2. Clauses.
        $clauseIds = [];
        foreach ([['4.1', 'Understanding the organization and its context'], ['4.2', 'Understanding the needs and expectations of interested parties'], ['8.1', 'Operational planning and control']] as [$number, $title]) {
            $clauseIds[$number] = $this->postJson(route('iso-catalog.admin.clauses.store'), [
                'edition_id' => $editionId,
                'clause_number' => $number,
                'title' => ['en' => $title],
                'structure_verified_status' => 'verified',
            ])->assertCreated()->json('data.id');
        }

        // 3. Module and field groups.
        $moduleId = $this->postJson(route('iso-catalog.admin.modules.store'), [
            'technical_key' => 'bcms',
            'name' => ['en' => 'Business continuity'],
            'description' => ['en' => 'ISO 22301 business continuity management system'],
            'is_active' => true,
        ])->assertCreated()->json('data.id');

        $contextGroupId = $this->postJson(route('iso-catalog.admin.field-groups.store'), [
            'technical_key' => 'bcms_context',
            'module_id' => $moduleId,
            'name' => ['en' => 'Context'],
            'display_order' => 1,
        ])->assertCreated()->json('data.id');

        $operationsGroupId = $this->postJson(route('iso-catalog.admin.field-groups.store'), [
            'technical_key' => 'bcms_operations',
            'module_id' => $moduleId,
            'name' => ['en' => 'Operations'],
            'display_order' => 2,
        ])->assertCreated()->json('data.id');

        // 4. Lookup and validation rule.
        $lookupId = $this->postJson(route('iso-catalog.admin.lookup-sets.store'), [
            'technical_key' => 'bcms_priority',
            'label_key' => ['en' => 'Priority'],
            'version' => 1,
            'is_active' => true,
            'values' => [
                ['value_key' => 'critical', 'label_key' => ['en' => 'Critical'], 'sort_order' => 1, 'is_active' => true],
                ['value_key' => 'important', 'label_key' => ['en' => 'Important'], 'sort_order' => 2, 'is_active' => true],
                ['value_key' => 'routine', 'label_key' => ['en' => 'Routine'], 'sort_order' => 3, 'is_active' => true],
            ],
        ])->assertCreated()->json('data.id');

        $ruleId = $this->postJson(route('iso-catalog.admin.validation-rules.store'), [
            'rule_id' => 'VR-22301-255',
            'rule_type' => 'max_length',
            'description' => 'ISO 22301 text fields',
            'default_message_key' => 'validation.max.string',
            'parameters' => ['max' => 255],
            'status' => 'active',
        ])->assertCreated()->json('data.id');

        // 5. Fields, including pivots and a declarative dependency.
        $scopeFieldId = $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => 'bcms_scope',
            'label_key' => 'flinkiso_catalog.fields.bcms_scope',
            'label_en' => 'Scope of the BCMS',
            'field_group_id' => $contextGroupId,
            'data_type' => 'text',
            'required_rule' => 'always',
            'reusable_scope' => 'module',
            'module_key' => 'bcms',
            'standard_code' => 'ISO22301',
            'display_order' => 10,
            'clause_ids' => [$clauseIds['4.1']],
            'edition_ids' => [$editionId],
            'validation_rule_ids' => [$ruleId],
        ])->assertCreated()->json('data.id');

        $priorityFieldId = $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => 'bcms_priority',
            'label_key' => 'flinkiso_catalog.fields.bcms_priority',
            'label_en' => 'Business continuity priority',
            'field_group_id' => $operationsGroupId,
            'data_type' => 'enum',
            'required_rule' => 'conditional',
            'required_condition' => 'bcms_scope is not empty',
            'reusable_scope' => 'module',
            'module_key' => 'bcms',
            'standard_code' => 'ISO22301',
            'lookup_key' => 'bcms_priority',
            'display_order' => 20,
            'clause_ids' => [$clauseIds['8.1']],
            'edition_ids' => [$editionId],
        ])->assertCreated()->json('data.id');

        $dependencyId = $this->postJson(route('iso-catalog.admin.dependencies.store'), [
            'dependency_key' => 'bcms_priority_required_when_scope',
            'source_field_id' => $scopeFieldId,
            'target_field_id' => $priorityFieldId,
            'condition_expression' => 'not_empty(bcms_scope)',
            'action' => 'require',
            'parameters' => ['target' => 'bcms_priority'],
            'status' => 'active',
        ])->assertCreated()->json('data.id');

        // 6. Draft, Quality Manager review and four-eyes publication.
        $versionId = $this->postJson(route('iso-catalog.admin.versions.store'), [
            'standard_id' => $standardId,
            'notes' => 'ISO 22301:2019 created entirely through the admin UI',
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->qualityManager)->postJson(route('iso-catalog.admin.versions.comments.store', $versionId), [
            'comment' => 'Reviewed against the published ISO 22301:2019 structure.',
        ])->assertCreated();

        $this->actingAs($this->admin)->postJson(route('iso-catalog.admin.versions.publish', $versionId), [
            'confirmed_by' => $this->secondAdmin->id,
            'note' => 'Publication confirmed by a second administrator.',
        ])->assertOk()->assertJsonPath('data.status', 'published');

        // 7. Everything is data driven: rows exist, fields are active, schema resolves.
        $this->assertDatabaseHas('iso_catalog_standards', ['code' => 'ISO22301', 'is_active' => true]);
        $this->assertDatabaseHas('iso_catalog_editions', ['id' => $editionId, 'standard_id' => $standardId, 'version_year' => 2019]);
        $this->assertDatabaseHas('iso_catalog_clauses', ['id' => $clauseIds['4.2'], 'clause_number' => '4.2']);
        $this->assertDatabaseHas('iso_catalog_modules', ['id' => $moduleId, 'technical_key' => 'bcms']);
        $this->assertDatabaseHas('iso_catalog_field_groups', ['id' => $contextGroupId, 'technical_key' => 'bcms_context']);
        $this->assertDatabaseHas('iso_catalog_lookups', ['id' => $lookupId, 'technical_key' => 'bcms_priority']);
        $this->assertDatabaseHas('iso_catalog_lookup_values', ['lookup_id' => $lookupId, 'value_key' => 'critical']);
        $this->assertDatabaseHas('iso_catalog_validation_rules', ['id' => $ruleId, 'rule_id' => 'VR-22301-255']);
        $this->assertDatabaseHas('iso_catalog_dependencies', ['id' => $dependencyId, 'dependency_key' => 'bcms_priority_required_when_scope']);
        $this->assertDatabaseHas('iso_catalog_field_clauses', ['field_id' => $scopeFieldId, 'clause_id' => $clauseIds['4.1']]);
        $this->assertDatabaseHas('iso_catalog_field_editions', ['field_id' => $scopeFieldId, 'edition_id' => $editionId]);
        $this->assertDatabaseHas('iso_catalog_field_validation_rules', ['field_id' => $scopeFieldId, 'validation_rule_id' => $ruleId]);

        $this->assertSame('active', IsoCatalogField::findOrFail($scopeFieldId)->status);
        $this->assertSame('active', IsoCatalogField::findOrFail($priorityFieldId)->status);

        $schema = app(CatalogSchemaService::class)->fieldsForModule($moduleId, $editionId);
        $keys = array_map(fn (IsoCatalogField $field) => $field->technical_key, $schema);
        $this->assertContains('bcms_scope', $keys);
        $this->assertContains('bcms_priority', $keys);

        $pinned = app(CatalogSchemaService::class)->pinnedVersion($editionId);
        $this->assertNotNull($pinned);
        $this->assertSame($versionId, $pinned->id);

        // 8. The published snapshot is complete and immutable evidence.
        $version = IsoCatalogVersion::findOrFail($versionId);
        $this->assertSame('published', $version->status);
        $this->assertSame('ISO22301', $version->snapshot['standard_code']);
        $this->assertSame(64, strlen((string) $version->content_hash));
        $this->assertTrue(collect($version->snapshot['tables']['iso_catalog_standards'])->contains(fn ($row) => $row['code'] === 'ISO22301'));
        $this->assertTrue(collect($version->snapshot['tables']['iso_catalog_fields'])->contains(fn ($row) => $row['technical_key'] === 'bcms_scope'));

        // 9. Export exposes the new standard through natural keys.
        $export = app(CatalogDefinitionExchangeService::class)->export();
        $this->assertContains('ISO22301', array_column($export['standards'], 'code'));
        $this->assertContains('bcms', array_column($export['modules'], 'technical_key'));
        $this->assertContains('bcms_scope', array_column($export['fields'], 'technical_key'));

        // 10. No application source references the new standard: it is pure data.
        $offenders = [];
        foreach (File::allFiles(app_path()) as $file) {
            if (!in_array($file->getExtension(), ['php'], true)) {
                continue;
            }
            if (str_contains(File::get($file->getPathname()), '22301')) {
                $offenders[] = $file->getRelativePathname();
            }
        }
        $this->assertSame([], $offenders, 'ISO 22301 must not require application code changes.');

        $this->assertNotNull(IsoCatalogStandard::find($standardId));
        $this->assertNotNull(IsoCatalogEdition::find($editionId));
        $this->assertNotNull(IsoCatalogModule::find($moduleId));
    }

    private function seedAuthMatrix(): void
    {
        foreach (['admin' => true, 'quality_manager' => false, 'auditor' => false, 'process_owner' => false, 'catalog_editor' => false] as $name => $isAdmin) {
            Role::updateOrCreate(['name' => $name], ['is_admin' => $isAdmin, 'created_at' => time()]);
        }

        $this->seed(AuthPermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        foreach (AuthPermissionSeeder::names() as $name) {
            Gate::define($name, fn ($user) => $user->hasPermission($name));
        }
        Cache::forget('sections');
    }

    private function makeUser(string $roleName): User
    {
        $role = Role::where('name', $roleName)->firstOrFail();
        $this->userSequence++;

        return User::forceCreate([
            'full_name' => ucfirst(str_replace('_', ' ', $roleName)) . ' ' . $this->userSequence,
            'role_name' => $roleName,
            'role_id' => $role->id,
            'email' => $roleName . $this->userSequence . '@m128-ext.test',
            'password' => 'x',
            'status' => 'active',
            'created_at' => time(),
        ]);
    }
}

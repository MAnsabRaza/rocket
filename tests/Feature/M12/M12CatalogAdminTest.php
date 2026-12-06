<?php

namespace Tests\Feature\M12;

use App\Models\FlinkISO\IsoAuditLog;
use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogDependency;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogLookup;
use App\Models\IsoCatalogLookupValue;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Models\IsoCatalogValidationRule;
use App\Models\IsoCatalogVersion;
use App\Models\IsoCatalogVersionComment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Section;
use App\Services\FlinkISO\DynamicForm\CatalogSchemaService;
use App\Services\IsoCatalog\CatalogCache;
use App\Services\IsoCatalog\CatalogDefinitionExchangeService;
use App\User;
use Database\Seeders\FlinkISO\Auth\PermissionSeeder as AuthPermissionSeeder;
use Database\Seeders\FlinkISO\Auth\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * M12.8 catalog administration C1-C14.
 *
 * The suite exercises the additive admin surface only. Existing M12.1-M12.7
 * routes, controllers, models and migrations are asserted to remain present.
 */
class M12CatalogAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $secondAdmin;
    private User $qualityManager;
    private User $auditor;
    private User $editor;
    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Rocket LMS invalidates sessions without a UserLoginHistory row; tests authenticate via actingAs.
        $this->withoutMiddleware([\App\Http\Middleware\SessionValidity::class]);

        // The application exception handler renders HTML error pages for JSON requests too.
        // Bind a test-only handler that honours Accept: application/json so 403/422/404
        // assertions observe real status codes instead of an HTML error view.
        $this->app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class($this->app) extends \App\Exceptions\Handler {
            public function render($request, \Throwable $e)
            {
                if ($request->expectsJson()) {
                    if ($e instanceof \Illuminate\Validation\ValidationException) {
                        return response()->json([
                            'message' => $e->getMessage(),
                            'errors' => $e->errors(),
                        ], $e->status ?? 422);
                    }
                    if ($e instanceof \Illuminate\Auth\Access\AuthorizationException) {
                        return response()->json(['message' => $e->getMessage() ?: 'This action is unauthorized.'], 403);
                    }
                    if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                        return response()->json(['message' => 'Not found.'], 404);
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
        $this->auditor = $this->makeUser('auditor');
        $this->editor = $this->makeUser('catalog_editor');
    }

    /** C1: routes are registered under iso-catalog/admin and the M12.1 surface is untouched. */
    public function testC01RouteSurfaceIsAdditive(): void
    {
        $names = collect(app('router')->getRoutes())->map->getName()->filter()->values();

        foreach ([
            'iso-catalog.admin.exchange.index', 'iso-catalog.admin.export', 'iso-catalog.admin.import',
            'iso-catalog.admin.versions.index', 'iso-catalog.admin.versions.create', 'iso-catalog.admin.versions.store',
            'iso-catalog.admin.versions.show', 'iso-catalog.admin.versions.publish', 'iso-catalog.admin.versions.retire',
            'iso-catalog.admin.versions.comments.store', 'iso-catalog.admin.versions.return',
        ] as $name) {
            $this->assertTrue($names->contains($name), "Missing route $name");
        }
        foreach (['standards', 'editions', 'clauses', 'modules', 'field-groups', 'fields', 'lookup-sets', 'validation-rules', 'dependencies'] as $entity) {
            foreach (['index', 'create', 'store', 'show', 'edit', 'update', 'destroy'] as $action) {
                $this->assertTrue($names->contains("iso-catalog.admin.$entity.$action"), "Missing $entity.$action");
            }
        }

        $this->assertSame(url('/iso-catalog/admin/standards'), route('iso-catalog.admin.standards.index'));
        $this->assertContains('can:admin_iso_catalog_list', app('router')->getRoutes()->getByName('iso-catalog.admin.standards.index')->gatherMiddleware());

        // M12.1 signed-off routes still resolve.
        $this->assertTrue($names->contains('admin.flinkiso.catalog.standards.index'));
        $this->assertTrue($names->contains('admin.flinkiso.catalog.fields.index'));
    }

    /** C2: Gate-driven permission matrix; a non-admin role with the gate can manage. */
    public function testC02PermissionMatrixIsGateDriven(): void
    {
        $this->actingAs($this->admin)->getJson(route('iso-catalog.admin.standards.index'))->assertOk();

        $this->actingAs($this->qualityManager)->getJson(route('iso-catalog.admin.standards.index'))->assertOk();
        $this->actingAs($this->qualityManager)->getJson(route('iso-catalog.admin.standards.create'))->assertForbidden();
        $this->actingAs($this->qualityManager)->postJson(route('iso-catalog.admin.standards.store'), ['code' => 'QM1', 'title' => 'QM'])->assertForbidden();
        $this->actingAs($this->qualityManager)->getJson(route('iso-catalog.admin.exchange.index'))->assertForbidden();
        $this->actingAs($this->qualityManager)->getJson(route('iso-catalog.admin.export'))->assertForbidden();

        $this->actingAs($this->auditor)->getJson(route('iso-catalog.admin.standards.index'))->assertOk();
        $this->actingAs($this->auditor)->getJson(route('iso-catalog.admin.standards.create'))->assertForbidden();

        // catalog_editor is not an admin role but holds list+manage gates.
        $this->actingAs($this->editor)->postJson(route('iso-catalog.admin.standards.store'), [
            'code' => 'EDITOR1', 'title' => 'Created by a non-admin gate holder', 'is_active' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('iso_catalog_standards', ['code' => 'EDITOR1']);

        // Source-level proof that role names are not hardcoded in M12.8 code.
        $files = array_merge(glob(app_path('Http/Controllers/IsoCatalog/Admin/*.php')), [
            app_path('Services/IsoCatalog/CatalogVersionService.php'),
            app_path('Services/IsoCatalog/CatalogDefinitionExchangeService.php'),
        ]);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            $this->assertStringNotContainsString('role_name', $source, basename($file));
            $this->assertStringNotContainsString('->role', $source, basename($file));
        }
    }

    /** C3: standard CRUD plus dependency-aware delete guard. */
    public function testC03StandardCrud(): void
    {
        $this->actingAs($this->admin);
        $created = $this->postJson(route('iso-catalog.admin.standards.store'), [
            'code' => 'ISO37001', 'title' => 'Anti-bribery', 'is_active' => true,
        ])->assertCreated()->json('data');
        $id = $created['id'];

        $this->getJson(route('iso-catalog.admin.standards.show', $id))->assertOk()->assertJsonPath('data.code', 'ISO37001');
        $this->putJson(route('iso-catalog.admin.standards.update', $id), [
            'code' => 'ISO37001', 'title' => 'Anti-bribery systems', 'is_active' => true,
        ])->assertOk();

        $this->postJson(route('iso-catalog.admin.editions.store'), [
            'standard_id' => $id, 'version_year' => 2021, 'status' => 'active',
        ])->assertCreated();
        $this->deleteJson(route('iso-catalog.admin.standards.destroy', $id))->assertStatus(422);

        $clean = $this->postJson(route('iso-catalog.admin.standards.store'), [
            'code' => 'ISO37002', 'title' => 'Clean delete', 'is_active' => true,
        ])->assertCreated()->json('data.id');
        $this->deleteJson(route('iso-catalog.admin.standards.destroy', $clean))->assertOk();
        $this->assertDatabaseMissing('iso_catalog_standards', ['id' => $clean]);
    }

    /** C4: edition and clause CRUD, unique scoping and delete guards. */
    public function testC04EditionAndClauseCrud(): void
    {
        $this->actingAs($this->admin);
        $standardId = $this->createStandard('ISO21001');

        $edition = $this->postJson(route('iso-catalog.admin.editions.store'), [
            'standard_id' => $standardId, 'version_year' => 2018, 'published_date' => '2018-03-01', 'status' => 'active',
        ])->assertCreated()->json('data');
        $this->postJson(route('iso-catalog.admin.editions.store'), [
            'standard_id' => $standardId, 'version_year' => 2018, 'status' => 'active',
        ])->assertStatus(422);

        $clause = $this->postJson(route('iso-catalog.admin.clauses.store'), [
            'edition_id' => $edition['id'], 'clause_number' => '4.1',
            'title' => ['en' => 'Context'], 'structure_verified_status' => 'verified',
        ])->assertCreated()->json('data');
        $this->postJson(route('iso-catalog.admin.clauses.store'), [
            'edition_id' => $edition['id'], 'clause_number' => '4.1', 'title' => ['en' => 'Duplicate'],
        ])->assertStatus(422);

        $this->deleteJson(route('iso-catalog.admin.editions.destroy', $edition['id']))->assertStatus(422);
        $this->deleteJson(route('iso-catalog.admin.clauses.destroy', $clause['id']))->assertOk();
        $this->deleteJson(route('iso-catalog.admin.editions.destroy', $edition['id']))->assertOk();
    }

    /** C5: module and field-group CRUD with hierarchy guards. */
    public function testC05ModuleAndFieldGroupCrud(): void
    {
        $this->actingAs($this->admin);
        $module = $this->postJson(route('iso-catalog.admin.modules.store'), [
            'technical_key' => 'env', 'name' => ['en' => 'Environment'], 'description' => ['en' => 'Environmental module'],
        ])->assertCreated()->json('data');
        $this->postJson(route('iso-catalog.admin.modules.store'), [
            'technical_key' => 'env', 'name' => ['en' => 'Duplicate'],
        ])->assertStatus(422);

        $group = $this->postJson(route('iso-catalog.admin.field-groups.store'), [
            'technical_key' => 'env_aspects', 'module_id' => $module['id'], 'name' => ['en' => 'Aspects'], 'display_order' => 2,
        ])->assertCreated()->json('data');

        $this->deleteJson(route('iso-catalog.admin.modules.destroy', $module['id']))->assertStatus(422);
        $this->deleteJson(route('iso-catalog.admin.field-groups.destroy', $group['id']))->assertOk();
        $this->deleteJson(route('iso-catalog.admin.modules.destroy', $module['id']))->assertOk();
    }

    /** C6: field CRUD, working-copy status, immutable identity and retire-not-delete. */
    public function testC06FieldCrudRetiresInsteadOfDeleting(): void
    {
        $this->actingAs($this->admin);
        $defs = $this->createFieldContext('qms', 'qms_context');

        $field = $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => 'qms_scope', 'label_key' => 'flinkiso_catalog.fields.qms_scope', 'label_en' => 'Scope',
            'field_group_id' => $defs['group_id'], 'data_type' => 'string', 'required_rule' => 'always',
            'reusable_scope' => 'module', 'module_key' => 'qms', 'standard_code' => 'ISO9001X',
            'clause_ids' => [$defs['clause_id']], 'edition_ids' => [$defs['edition_id']],
            'validation_rule_ids' => [$defs['rule_id']],
        ])->assertCreated()->json('data');

        $this->assertSame('proposed', $field['status']);
        $this->assertDatabaseHas('iso_catalog_field_clauses', ['field_id' => $field['id'], 'clause_id' => $defs['clause_id']]);
        $this->assertDatabaseHas('iso_catalog_field_editions', ['field_id' => $field['id'], 'edition_id' => $defs['edition_id']]);
        $this->assertDatabaseHas('iso_catalog_field_validation_rules', ['field_id' => $field['id'], 'validation_rule_id' => $defs['rule_id']]);

        $this->putJson(route('iso-catalog.admin.fields.update', $field['id']), [
            'technical_key' => 'qms_scope_renamed', 'label_key' => 'flinkiso_catalog.fields.qms_scope',
            'data_type' => 'string', 'required_rule' => 'always', 'reusable_scope' => 'module',
        ])->assertStatus(422);

        $this->putJson(route('iso-catalog.admin.fields.update', $field['id']), [
            'label_key' => 'flinkiso_catalog.fields.qms_scope', 'label_en' => 'Scope updated',
            'data_type' => 'string', 'required_rule' => 'always', 'reusable_scope' => 'module',
        ])->assertOk()->assertJsonPath('data.label_en', 'Scope updated');

        $this->deleteJson(route('iso-catalog.admin.fields.destroy', $field['id']))->assertOk();
        $this->assertDatabaseHas('iso_catalog_fields', ['id' => $field['id'], 'status' => 'retired']);
    }

    /** C7: lookup sets, nested values, mirror table and deactivation semantics. */
    public function testC07LookupSetAndValuesCrud(): void
    {
        $this->actingAs($this->admin);
        $lookup = $this->postJson(route('iso-catalog.admin.lookup-sets.store'), [
            'technical_key' => 'risk_level', 'label_key' => ['en' => 'Risk level'], 'version' => 1, 'is_active' => true,
            'values' => [
                ['value_key' => 'low', 'label_key' => ['en' => 'Low'], 'sort_order' => 1, 'is_active' => true],
                ['value_key' => 'high', 'label_key' => ['en' => 'High'], 'sort_order' => 2, 'is_active' => true],
            ],
        ])->assertCreated()->json('data');

        $this->assertDatabaseHas('iso_catalog_lookup_values', ['lookup_id' => $lookup['id'], 'value_key' => 'low']);
        $this->assertDatabaseHas('iso_catalog_lookup_sets', ['set_key' => 'risk_level', 'version' => 1]);

        $value = $this->postJson(route('iso-catalog.admin.lookup-sets.values.store', $lookup['id']), [
            'value_key' => 'medium', 'label_key' => ['en' => 'Medium'], 'sort_order' => 3,
        ])->assertCreated()->json('data');

        $this->putJson(route('iso-catalog.admin.lookup-sets.values.update', [$lookup['id'], $value['id']]), [
            'label_key' => ['en' => 'Medium updated'], 'sort_order' => 4,
        ])->assertOk();

        $this->deleteJson(route('iso-catalog.admin.lookup-sets.values.destroy', [$lookup['id'], $value['id']]))->assertOk();
        $this->assertDatabaseHas('iso_catalog_lookup_values', ['id' => $value['id'], 'is_active' => false]);

        $field = $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => 'risk_level_field', 'label_key' => 'flinkiso_catalog.fields.risk_level_field',
            'data_type' => 'enum', 'required_rule' => 'optional', 'reusable_scope' => 'module', 'lookup_key' => 'risk_level',
        ])->assertCreated()->json('data');
        $this->deleteJson(route('iso-catalog.admin.lookup-sets.destroy', $lookup['id']))->assertStatus(422);

        $this->deleteJson(route('iso-catalog.admin.fields.destroy', $field['id']))->assertOk();
        // Retiring the field still keeps its lookup reference; remove the reference before deleting the set.
        DB::table('iso_catalog_fields')->where('id', $field['id'])->update(['lookup_key' => null]);
        $this->deleteJson(route('iso-catalog.admin.lookup-sets.destroy', $lookup['id']))->assertOk();
        $this->assertDatabaseMissing('iso_catalog_lookup_sets', ['set_key' => 'risk_level']);
    }

    /** C8: validation rule CRUD, identity immutability and reference guard. */
    public function testC08ValidationRuleCrud(): void
    {
        $this->actingAs($this->admin);
        $rule = $this->postJson(route('iso-catalog.admin.validation-rules.store'), [
            'rule_id' => 'VR-901', 'rule_type' => 'max_length', 'description' => 'Maximum length',
            'default_message_key' => 'validation.max', 'parameters' => ['max' => 120], 'status' => 'active',
        ])->assertCreated()->json('data');

        $this->postJson(route('iso-catalog.admin.validation-rules.store'), [
            'rule_id' => 'VR-901', 'rule_type' => 'required',
        ])->assertStatus(422);

        $this->putJson(route('iso-catalog.admin.validation-rules.update', $rule['id']), [
            'rule_id' => 'VR-902', 'rule_type' => 'max_length',
        ])->assertStatus(422);
        $this->putJson(route('iso-catalog.admin.validation-rules.update', $rule['id']), [
            'rule_type' => 'max_length', 'description' => 'Updated',
        ])->assertOk()->assertJsonPath('data.description', 'Updated');

        $field = $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => 'rule_bound_field', 'label_key' => 'flinkiso_catalog.fields.rule_bound_field',
            'data_type' => 'string', 'required_rule' => 'optional', 'reusable_scope' => 'module',
            'validation_rule_ids' => [$rule['id']],
        ])->assertCreated()->json('data');
        $this->deleteJson(route('iso-catalog.admin.validation-rules.destroy', $rule['id']))->assertStatus(422);

        $free = $this->postJson(route('iso-catalog.admin.validation-rules.store'), [
            'rule_id' => 'VR-903', 'rule_type' => 'required',
        ])->assertCreated()->json('data');
        $this->deleteJson(route('iso-catalog.admin.validation-rules.destroy', $free['id']))->assertOk();
        $this->assertDatabaseMissing('iso_catalog_validation_rules', ['id' => $free['id']]);
    }

    /** C9: declarative dependency CRUD and validation. */
    public function testC09DependencyCrud(): void
    {
        $this->actingAs($this->admin);
        $source = $this->createField('dep_source');
        $target = $this->createField('dep_target');

        $dependency = $this->postJson(route('iso-catalog.admin.dependencies.store'), [
            'dependency_key' => 'dep_owner_required', 'source_field_id' => $source['id'], 'target_field_id' => $target['id'],
            'condition_expression' => 'status_in(active)', 'action' => 'require',
            'parameters' => ['target' => 'dep_target'], 'status' => 'active',
        ])->assertCreated()->json('data');

        $this->postJson(route('iso-catalog.admin.dependencies.store'), [
            'dependency_key' => 'dep_owner_required', 'source_field_id' => $source['id'],
            'condition_expression' => 'status_in(active)', 'action' => 'require',
        ])->assertStatus(422);

        $this->postJson(route('iso-catalog.admin.dependencies.store'), [
            'dependency_key' => 'dep_self', 'source_field_id' => $source['id'], 'target_field_id' => $source['id'],
            'condition_expression' => 'x', 'action' => 'show',
        ])->assertStatus(422);

        $this->putJson(route('iso-catalog.admin.dependencies.update', $dependency['id']), [
            'dependency_key' => 'dep_renamed', 'source_field_id' => $source['id'],
            'condition_expression' => 'status_in(active)', 'action' => 'hide',
        ])->assertStatus(422);
        $this->putJson(route('iso-catalog.admin.dependencies.update', $dependency['id']), [
            'source_field_id' => $source['id'], 'condition_expression' => 'status_in(active)', 'action' => 'hide',
        ])->assertOk()->assertJsonPath('data.action', 'hide');

        $this->deleteJson(route('iso-catalog.admin.dependencies.destroy', $dependency['id']))->assertOk();
        $this->assertDatabaseMissing('iso_catalog_dependencies', ['id' => $dependency['id']]);
    }

    /** C10: draft -> review -> publish (four eyes) -> immutable -> retire, with cache and audit. */
    public function testC10VersionLifecycle(): void
    {
        $this->actingAs($this->admin);
        $standardId = $this->createStandard('ISO22301X');
        $editionId = $this->postJson(route('iso-catalog.admin.editions.store'), [
            'standard_id' => $standardId, 'version_year' => 2019, 'status' => 'active',
        ])->assertCreated()->json('data.id');
        $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => 'bcms_scope', 'label_key' => 'flinkiso_catalog.fields.bcms_scope',
            'data_type' => 'string', 'required_rule' => 'always', 'reusable_scope' => 'module',
            'module_key' => 'bcms', 'standard_code' => 'ISO22301X', 'edition_ids' => [$editionId],
        ])->assertCreated();

        $versionId = $this->postJson(route('iso-catalog.admin.versions.store'), [
            'standard_id' => $standardId, 'notes' => 'Initial draft',
        ])->assertCreated()->json('data.id');
        $this->assertSame('draft', IsoCatalogVersion::find($versionId)->status);
        $this->assertSame(1, IsoCatalogVersionComment::where('version_id', $versionId)->count());

        // Quality Manager can comment and return a draft but cannot manage or publish.
        $this->actingAs($this->qualityManager)->postJson(route('iso-catalog.admin.versions.comments.store', $versionId), [
            'comment' => 'Please add scope details',
        ])->assertCreated();
        $this->actingAs($this->qualityManager)->postJson(route('iso-catalog.admin.versions.return', $versionId), [
            'comment' => 'Returned for revision',
        ])->assertCreated()->assertJsonPath('status', 'returned');
        $this->actingAs($this->qualityManager)->postJson(route('iso-catalog.admin.versions.publish', $versionId), [
            'confirmed_by' => $this->secondAdmin->id,
        ])->assertForbidden();

        // Four-eyes: the publisher cannot confirm their own publication.
        $stampBefore = app(CatalogCache::class)->stamp();
        $this->actingAs($this->admin)->postJson(route('iso-catalog.admin.versions.publish', $versionId), [
            'confirmed_by' => $this->admin->id,
        ])->assertForbidden();

        $this->actingAs($this->admin)->postJson(route('iso-catalog.admin.versions.publish', $versionId), [
            'confirmed_by' => $this->secondAdmin->id, 'note' => 'Published after review',
        ])->assertOk()->assertJsonPath('data.status', 'published');

        $published = IsoCatalogVersion::findOrFail($versionId);
        $this->assertNotNull($published->content_hash);
        $this->assertSame(64, strlen($published->content_hash));
        $this->assertSame('ISO22301X', $published->snapshot['standard_code']);
        $this->assertSame($this->secondAdmin->id, $published->confirmed_by);
        $this->assertNotSame($stampBefore, app(CatalogCache::class)->stamp());
        $this->assertSame('active', IsoCatalogField::where('technical_key', 'bcms_scope')->value('status'));

        $events = IsoAuditLog::where('auditable_id', $versionId)->pluck('event')->all();
        foreach (['catalog.version.draft_created', 'catalog.version.returned', 'catalog.version.published'] as $event) {
            $this->assertContains($event, $events);
        }

        // Published versions are immutable.
        try {
            $published->update(['status' => 'draft']);
            $this->fail('Published version update should be rejected.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        $snapshot = $published->snapshot;
        $hash = $published->content_hash;
        $stampPublished = app(CatalogCache::class)->stamp();
        $this->actingAs($this->admin)->postJson(route('iso-catalog.admin.versions.retire', $versionId), [
            'reason' => 'Superseded',
        ])->assertOk()->assertJsonPath('data.status', 'retired');

        $retired = IsoCatalogVersion::findOrFail($versionId);
        $this->assertSame('retired', $retired->status);
        $this->assertSame($snapshot, $retired->snapshot);
        $this->assertSame($hash, $retired->content_hash);
        $this->assertNotSame($stampPublished, app(CatalogCache::class)->stamp());
        $this->assertContains('catalog.version.retired', IsoAuditLog::where('auditable_id', $versionId)->pluck('event')->all());
        $this->assertDatabaseHas('iso_catalog_versions', ['id' => $versionId]);
    }

    /** C11: JSON export uses natural keys and covers every definition family. */
    public function testC11JsonExport(): void
    {
        $this->actingAs($this->admin);
        $defs = $this->createFieldContext('exp', 'exp_group');
        $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => 'exp_field', 'label_key' => 'flinkiso_catalog.fields.exp_field',
            'data_type' => 'string', 'required_rule' => 'optional', 'reusable_scope' => 'module',
            'standard_code' => 'ISO9001X', 'field_group_id' => $defs['group_id'],
            'clause_ids' => [$defs['clause_id']], 'edition_ids' => [$defs['edition_id']],
        ])->assertCreated();

        $response = $this->getJson(route('iso-catalog.admin.export'))->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));

        $payload = $response->json();
        $this->assertSame(CatalogDefinitionExchangeService::FORMAT, $payload['format']);
        $this->assertSame('1.0', $payload['schema_version']);
        foreach (['standards', 'editions', 'clauses', 'modules', 'field_groups', 'fields', 'lookups', 'validation_rules', 'dependencies', 'field_dependencies'] as $key) {
            $this->assertArrayHasKey($key, $payload);
        }
        $this->assertContains('ISO9001X', array_column($payload['standards'], 'code'));
        $field = collect($payload['fields'])->firstWhere('technical_key', 'exp_field');
        $this->assertNotNull($field);
        $this->assertArrayNotHasKey('id', $field);
        $this->assertSame('exp_group', $field['field_group_key']);
        $this->assertSame('ISO9001X', $field['standard_code']);
    }

    /** C12: transactional JSON import, duplicate rejection and rollback on reference errors. */
    public function testC12JsonImportIsTransactional(): void
    {
        $this->actingAs($this->admin);
        $bundle = [
            'format' => CatalogDefinitionExchangeService::FORMAT,
            'schema_version' => '1.0',
            'standards' => [['code' => 'ISO45001X', 'title' => 'OH&S', 'is_active' => true]],
            'editions' => [['standard_code' => 'ISO45001X', 'version_year' => 2018, 'status' => 'active']],
            'clauses' => [['standard_code' => 'ISO45001X', 'version_year' => 2018, 'clause_number' => '5.1', 'title' => ['en' => 'Leadership']]],
            'modules' => [['technical_key' => 'ohs', 'name' => ['en' => 'OH&S']]],
            'field_groups' => [['technical_key' => 'ohs_leadership', 'module_key' => 'ohs', 'name' => ['en' => 'Leadership']]],
            'lookups' => [['technical_key' => 'ohs_status', 'label_key' => ['en' => 'Status'], 'values' => [['value_key' => 'active', 'label_key' => ['en' => 'Active']]]]],
            'validation_rules' => [['rule_id' => 'VR-910', 'rule_type' => 'max_length', 'parameters' => ['max' => 100]]],
            'fields' => [[
                'technical_key' => 'ohs_leader', 'label_key' => 'flinkiso_catalog.fields.ohs_leader', 'label_en' => 'Leader',
                'field_group_key' => 'ohs_leadership', 'data_type' => 'string', 'required_rule' => 'always',
                'reusable_scope' => 'module', 'module_key' => 'ohs', 'standard_code' => 'ISO45001X',
                'lookup_key' => 'ohs_status', 'validation_rule_ids' => ['VR-910'],
                'clauses' => [['standard_code' => 'ISO45001X', 'version_year' => 2018, 'clause_number' => '5.1']],
                'editions' => [['standard_code' => 'ISO45001X', 'version_year' => 2018]],
            ]],
            'dependencies' => [],
            'field_dependencies' => [],
        ];

        $this->postJson(route('iso-catalog.admin.import'), ['json_content' => json_encode($bundle)])->assertCreated();
        $this->assertDatabaseHas('iso_catalog_standards', ['code' => 'ISO45001X']);
        $this->assertDatabaseHas('iso_catalog_fields', ['technical_key' => 'ohs_leader']);
        $this->assertDatabaseHas('iso_catalog_lookups', ['technical_key' => 'ohs_status']);

        $this->postJson(route('iso-catalog.admin.import'), ['json_content' => json_encode($bundle)])->assertStatus(422);

        $rollback = [
            'format' => CatalogDefinitionExchangeService::FORMAT,
            'standards' => [['code' => 'ROLLBACKX', 'title' => 'Rollback']],
            'editions' => [['standard_code' => 'MISSING', 'version_year' => 2020]],
        ];
        $this->postJson(route('iso-catalog.admin.import'), ['json_content' => json_encode($rollback)])->assertStatus(422);
        $this->assertDatabaseMissing('iso_catalog_standards', ['code' => 'ROLLBACKX']);

        $this->postJson(route('iso-catalog.admin.import'), ['json_content' => '{not json'])->assertStatus(422);
    }

    /** C13: every admin view and partial exists; HTML index renders for an authorized user. */
    public function testC13AdminViewsExist(): void
    {
        foreach ([
            'iso-catalog.admin.layouts.app', 'iso-catalog.admin.partials.index',
            'iso-catalog.admin.partials.form', 'iso-catalog.admin.partials.show',
            'iso-catalog.admin.exchange', 'iso-catalog.admin.versions.index',
            'iso-catalog.admin.versions.create', 'iso-catalog.admin.versions.show',
        ] as $view) {
            $this->assertTrue(view()->exists($view), "Missing view $view");
        }
        foreach (['standards', 'editions', 'clauses', 'modules', 'field-groups', 'fields', 'lookup-sets', 'validation-rules', 'dependencies'] as $entity) {
            foreach (['index', 'create', 'edit', 'show'] as $page) {
                $view = "iso-catalog.admin.$entity.$page";
                $this->assertTrue(view()->exists($view), "Missing view $view");
            }
        }

        $this->actingAs($this->admin)->get(route('iso-catalog.admin.standards.index'))->assertOk()->assertSee('Standards');
        $this->actingAs($this->admin)->get(route('iso-catalog.admin.versions.index'))->assertOk();

        // Every entity index and create page must render for an administrator.
        foreach (['standards', 'editions', 'clauses', 'modules', 'field-groups', 'fields', 'lookup-sets', 'validation-rules', 'dependencies'] as $entity) {
            $this->actingAs($this->admin)->get(route("iso-catalog.admin.$entity.index"))->assertOk();
            $this->actingAs($this->admin)->get(route("iso-catalog.admin.$entity.create"))->assertOk();
        }
        $this->actingAs($this->admin)->get(route('iso-catalog.admin.versions.create'))->assertOk();
        $this->actingAs($this->admin)->get(route('iso-catalog.admin.exchange.index'))->assertOk();

        // The main admin sidebar exposes the M12.8 catalog links.
        $sidebar = view('admin.includes.sidebar.iso_catalog')->render();
        $this->assertStringContainsString(route('iso-catalog.admin.standards.index'), $sidebar);
        $this->assertStringContainsString(route('iso-catalog.admin.versions.index'), $sidebar);
        $this->assertStringContainsString(route('iso-catalog.admin.exchange.index'), $sidebar);
    }

    /** C14: UI-only extensibility proof — a brand new ISO standard is fully data driven. */
    public function testC14NewStandardNeedsNoCodeChanges(): void
    {
        $this->actingAs($this->admin);
        $standardId = $this->createStandard('ISO22301');

        $editionId = $this->postJson(route('iso-catalog.admin.editions.store'), [
            'standard_id' => $standardId, 'version_year' => 2019, 'published_date' => '2019-10-01', 'status' => 'active',
        ])->assertCreated()->json('data.id');
        $clauseId = $this->postJson(route('iso-catalog.admin.clauses.store'), [
            'edition_id' => $editionId, 'clause_number' => '4.1', 'title' => ['en' => 'Context of the organization'],
        ])->assertCreated()->json('data.id');
        $moduleId = $this->postJson(route('iso-catalog.admin.modules.store'), [
            'technical_key' => 'bcms', 'name' => ['en' => 'Business continuity'],
        ])->assertCreated()->json('data.id');
        $groupId = $this->postJson(route('iso-catalog.admin.field-groups.store'), [
            'technical_key' => 'bcms_context', 'module_id' => $moduleId, 'name' => ['en' => 'Context'],
        ])->assertCreated()->json('data.id');
        $lookupId = $this->postJson(route('iso-catalog.admin.lookup-sets.store'), [
            'technical_key' => 'bcms_priority', 'label_key' => ['en' => 'Priority'],
            'values' => [['value_key' => 'critical', 'label_key' => ['en' => 'Critical']]],
        ])->assertCreated()->json('data.id');
        $ruleId = $this->postJson(route('iso-catalog.admin.validation-rules.store'), [
            'rule_id' => 'VR-920', 'rule_type' => 'max_length', 'parameters' => ['max' => 255],
        ])->assertCreated()->json('data.id');
        $fieldId = $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => 'bcms_scope', 'label_key' => 'flinkiso_catalog.fields.bcms_scope', 'label_en' => 'Scope',
            'field_group_id' => $groupId, 'data_type' => 'string', 'required_rule' => 'always',
            'reusable_scope' => 'module', 'module_key' => 'bcms', 'standard_code' => 'ISO22301',
            'lookup_key' => 'bcms_priority', 'clause_ids' => [$clauseId], 'edition_ids' => [$editionId],
            'validation_rule_ids' => [$ruleId],
        ])->assertCreated()->json('data.id');

        $versionId = $this->postJson(route('iso-catalog.admin.versions.store'), [
            'standard_id' => $standardId, 'notes' => 'ISO 22301:2019 added through the UI',
        ])->assertCreated()->json('data.id');
        $this->postJson(route('iso-catalog.admin.versions.publish', $versionId), [
            'confirmed_by' => $this->secondAdmin->id,
        ])->assertOk();

        $this->assertDatabaseHas('iso_catalog_standards', ['code' => 'ISO22301', 'title' => 'ISO22301']);
        $this->assertDatabaseHas('iso_catalog_editions', ['standard_id' => $standardId, 'version_year' => 2019]);
        $this->assertDatabaseHas('iso_catalog_fields', ['technical_key' => 'bcms_scope', 'status' => 'active']);

        $schema = app(CatalogSchemaService::class)->fieldsForModule($moduleId, $editionId);
        $this->assertTrue(collect($schema)->contains(fn ($field) => $field->technical_key === 'bcms_scope'));
        $this->assertSame($versionId, app(CatalogSchemaService::class)->pinnedVersion($editionId)?->id);

        // The new standard is immediately available in the export and in every admin select.
        $export = app(CatalogDefinitionExchangeService::class)->export();
        $this->assertContains('ISO22301', array_column($export['standards'], 'code'));

        $this->assertNotNull(IsoCatalogLookup::find($lookupId));
        $this->assertNotNull(IsoCatalogFieldGroup::find($groupId));
        $this->assertNotNull(IsoCatalogClause::find($clauseId));
        $this->assertNotNull(IsoCatalogEdition::find($editionId));
        $this->assertNotNull(IsoCatalogValidationRule::find($ruleId));
        $this->assertNotNull(IsoCatalogField::find($fieldId));
    }

    private function seedAuthMatrix(): void
    {
        foreach (['admin' => true, 'quality_manager' => false, 'auditor' => false, 'process_owner' => false, 'catalog_editor' => false] as $name => $isAdmin) {
            Role::updateOrCreate(['name' => $name], ['is_admin' => $isAdmin, 'created_at' => time()]);
        }

        $this->seed(AuthPermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $editorRole = Role::where('name', 'catalog_editor')->firstOrFail();
        foreach (Section::whereIn('name', ['admin_iso_catalog_list', 'admin_iso_catalog_manage'])->get() as $section) {
            Permission::updateOrCreate(
                ['role_id' => $editorRole->id, 'section_id' => $section->id],
                ['allow' => true]
            );
        }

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
            'email' => $roleName . $this->userSequence . '@m128.test',
            'password' => 'x',
            'status' => 'active',
            'created_at' => time(),
        ]);
    }

    private function createStandard(string $code): int
    {
        return $this->postJson(route('iso-catalog.admin.standards.store'), [
            'code' => $code, 'title' => $code, 'is_active' => true,
        ])->assertCreated()->json('data.id');
    }

    /** @return array{edition_id:int, clause_id:int, group_id:int, rule_id:int} */
    private function createFieldContext(string $moduleKey, string $groupKey): array
    {
        $standardId = $this->createStandard('ISO9001X');
        $editionId = $this->postJson(route('iso-catalog.admin.editions.store'), [
            'standard_id' => $standardId, 'version_year' => 2015, 'status' => 'active',
        ])->assertCreated()->json('data.id');
        $clauseId = $this->postJson(route('iso-catalog.admin.clauses.store'), [
            'edition_id' => $editionId, 'clause_number' => '4.1', 'title' => ['en' => 'Context'],
        ])->assertCreated()->json('data.id');
        $moduleId = $this->postJson(route('iso-catalog.admin.modules.store'), [
            'technical_key' => $moduleKey, 'name' => ['en' => $moduleKey],
        ])->assertCreated()->json('data.id');
        $groupId = $this->postJson(route('iso-catalog.admin.field-groups.store'), [
            'technical_key' => $groupKey, 'module_id' => $moduleId, 'name' => ['en' => $groupKey],
        ])->assertCreated()->json('data.id');
        $ruleId = $this->postJson(route('iso-catalog.admin.validation-rules.store'), [
            'rule_id' => 'VR-900', 'rule_type' => 'max_length', 'parameters' => ['max' => 255],
        ])->assertCreated()->json('data.id');

        return [
            'edition_id' => $editionId, 'clause_id' => $clauseId, 'group_id' => $groupId, 'rule_id' => $ruleId,
        ];
    }

    /** @return array<string, mixed> */
    private function createField(string $key): array
    {
        return $this->postJson(route('iso-catalog.admin.fields.store'), [
            'technical_key' => $key, 'label_key' => 'flinkiso_catalog.fields.' . $key,
            'data_type' => 'string', 'required_rule' => 'optional', 'reusable_scope' => 'module',
        ])->assertCreated()->json('data');
    }
}

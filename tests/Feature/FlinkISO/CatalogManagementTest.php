<?php
namespace Tests\Feature\FlinkISO;

use App\Models\IsoCatalogClause;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogStandard;
use App\Repositories\FlinkISO\CatalogRepository;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Tests\FlinkISOTestCase;

class CatalogManagementTest extends FlinkISOTestCase
{
    private User $admin; private User $secondAdmin;
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users',function($t){$t->increments('id');$t->unsignedInteger('role_id')->nullable();$t->string('full_name')->nullable();$t->string('username')->nullable();$t->string('role_name')->nullable();$t->string('email')->nullable();$t->string('password')->nullable();$t->integer('created_at')->nullable();});
        (require base_path('database/migrations/2026_11_29_120000_create_iso_catalog_tables.php'))->up();
        (require base_path('database/migrations/2026_12_02_100005_create_iso_catalog_dependencies_and_equivalences.php'))->up();
        (require base_path('database/migrations/2026_12_02_100004_create_iso_catalog_versions_table.php'))->up();
        Schema::create('iso_audit_log',function($t){$t->bigIncrements('id');$t->unsignedBigInteger('organisation_id')->nullable();$t->unsignedInteger('actor_id')->nullable();$t->string('event',60);$t->string('auditable_type',100)->nullable();$t->unsignedBigInteger('auditable_id')->nullable();$t->json('before_state')->nullable();$t->json('after_state')->nullable();$t->text('reason')->nullable();$t->string('ip',45)->nullable();$t->timestamp('created_at')->nullable();});
        $a=DB::table('users')->insertGetId(['full_name'=>'Catalog Admin','username'=>'catalog-admin','email'=>'admin@example.test']);
        $b=DB::table('users')->insertGetId(['full_name'=>'Second Admin','username'=>'second-admin','email'=>'second@example.test']);
        $this->admin=User::findOrFail($a); $this->secondAdmin=User::findOrFail($b);
        Gate::define('admin_iso_catalog_list',fn()=>true);
        Gate::define('admin_iso_catalog_manage',fn($user)=>(int)$user->id===(int)$this->admin->id);
        Gate::define('admin_iso_catalog_publish',fn($user)=>in_array((int)$user->id,[(int)$this->admin->id,(int)$this->secondAdmin->id],true));
        $this->actingAs($this->admin);
        // The UI permission/form/controller code is under test; Rocket's unrelated legacy middleware needs its full LMS schema.
        $this->withoutMiddleware();
    }

    public function testAdminCanCreateStandard(): void { $row=app(CatalogRepository::class)->createEntity('standards',['code'=>'ISO 22301','title'=>'Security and resilience','is_active'=>true]); $this->assertSame('ISO 22301',$row->code); }
    public function testAdminCanCreateEdition(): void { $standard=$this->standard(); $edition=app(CatalogRepository::class)->createEntity('editions',['standard_id'=>$standard->id,'version_year'=>2019,'published_date'=>'2019-01-01','status'=>'active']); $this->assertSame(2019,(int)$edition->version_year); }
    public function testAdminCanCreateClause(): void { $edition=$this->edition(); $clause=app(CatalogRepository::class)->createEntity('clauses',['edition_id'=>$edition->id,'clause_number'=>'4.1','title'=>['en'=>'Context'],'structure_verified_status'=>'verified']); $this->assertSame('4.1',$clause->clause_number); }
    public function testAdminCanCreateField(): void { $standard=$this->standard(); $field=app(CatalogRepository::class)->createEntity('fields',$this->fieldPayload($standard)); $this->assertSame('bc_context',$field->technical_key); $this->assertSame('proposed',$field->status); }
    public function testAdminCanAssignFieldToClause(): void
    {
        $standard=$this->standard(); $edition=$this->edition($standard); $clause=\App\Models\IsoCatalogClause::create(['edition_id'=>$edition->id,'clause_number'=>'4.1','title'=>['en'=>'Context'],'structure_verified_status'=>'verified']);
        $field=app(CatalogRepository::class)->createEntity('fields',$this->fieldPayload($standard,['clause_ids'=>[$clause->id]]));
        $this->assertTrue($field->clauses()->whereKey($clause->id)->exists());
    }
    public function testAdminCanPublishCatalog(): void
    {
        $standard=$this->standard(); $version=app(CatalogRepository::class)->publishCatalog($standard->id,$this->admin,$this->secondAdmin);
        $this->assertSame('published',$version->status); $this->assertDatabaseHas('iso_catalog_versions',['standard_id'=>$standard->id,'version_no'=>1]);
    }
    public function testQualityManagerCannotManageCatalog(): void
    {
        $qm=User::findOrFail(DB::table('users')->insertGetId(['full_name'=>'QM','username'=>'qm','email'=>'qm@example.test'])); $this->actingAs($qm);
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class); app(CatalogRepository::class)->createEntity('standards',['code'=>'ISO 27001','title'=>'ISMS']);
    }
    public function testTechnicalKeyCannotBeChangedAfterCreation(): void
    {
        $standard=$this->standard(); $repo=app(CatalogRepository::class); $field=$repo->createEntity('fields',$this->fieldPayload($standard));
        try { $repo->updateEntity('fields',$field->id,$this->fieldPayload($standard,['technical_key'=>'changed_key'])); $this->fail('Technical key must be immutable after creation.'); }
        catch(\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('technical_key',$e->errors()); }
        $this->assertDatabaseHas('iso_catalog_fields',['id'=>$field->id,'technical_key'=>'bc_context']);
    }

    private function standard(): IsoCatalogStandard { return IsoCatalogStandard::create(['code'=>'ISO 22301','title'=>'Business continuity','is_active'=>true]); }
    private function edition(?IsoCatalogStandard $standard=null): \App\Models\IsoCatalogEdition { $standard=$standard ?: $this->standard(); return \App\Models\IsoCatalogEdition::create(['standard_id'=>$standard->id,'version_year'=>2019,'published_date'=>'2019-01-01','status'=>'active']); }
    private function fieldPayload(IsoCatalogStandard $standard,array $extra=[]): array { return array_merge(['technical_key'=>'bc_context','label_key'=>'flinkiso.fields.bc_context','data_type'=>'text','required_rule'=>'optional','reusable_scope'=>'standard','locale_coverage'=>['en','el'],'standard_code'=>$standard->code,'module_key'=>'business_continuity'], $extra); }
}

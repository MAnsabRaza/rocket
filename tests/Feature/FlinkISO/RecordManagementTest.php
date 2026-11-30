<?php
namespace Tests\Feature\FlinkISO;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use App\Repositories\FlinkISO\RecordRepository;
use App\Services\IsoCatalog\CatalogImportExportService;
use App\Services\IsoCatalog\ValidationEngine;
use App\Policies\RecordPolicy;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\FlinkISOTestCase;
use Tests\Support\RecordSqlite;

class RecordManagementTest extends FlinkISOTestCase
{
    use RecordSqlite;
    private IsoCatalogModule $module; private IsoCatalogStandard $standard; private IsoCatalogEdition $edition;
    protected function setUp(): void
    {
        parent::setUp(); $this->useIsoRecordSchema();
        $this->module=IsoCatalogModule::create(['technical_key'=>'qms_test','name'=>['en'=>'QMS'],'description'=>[],'is_active'=>true]);
        $this->standard=IsoCatalogStandard::create(['code'=>'ISO TEST','title'=>'Test standard','is_active'=>true]);
        $this->edition=IsoCatalogEdition::create(['standard_id'=>$this->standard->id,'version_year'=>2026,'status'=>'active']);
        IsoCatalogField::create(['technical_key'=>'qms_doc_title','label_key'=>'iso_content.library','label_en'=>'Document title','data_type'=>'text','required_rule'=>'always','validation_parameters'=>[],'locale_coverage'=>['en','el'],'reusable_scope'=>'module','status'=>'active','module_key'=>'qms_test']);
        foreach(['admin_iso_records_list','admin_iso_records_manage','admin_iso_records_submit','admin_iso_records_review','admin_iso_records_approve','admin_iso_records_publish','admin_iso_records_approve_override','admin_iso_records_rollback','admin_iso_records_export','admin_iso_records_import'] as $ability) Gate::define($ability,fn()=>true);
    }

    public function testUserCanCreateRecord(): void { $actor=$this->user(1); $record=$this->repo()->create($this->payload('QMS-1'),$actor); $this->assertDatabaseHas('iso_records',['technical_key'=>'QMS-1','status'=>'draft']); $this->assertSame('Record 1',$record->record_data['qms_doc_title']); }
    public function testUserCanSubmitRecord(): void { $actor=$this->user(1); $record=$this->repo()->create($this->payload('QMS-2'),$actor); $this->assertSame('submitted',$this->repo()->submit($record,$actor)->status); $this->assertDatabaseHas('iso_record_audit_log',['action'=>'submitted','old_status'=>'draft','new_status'=>'submitted']); }
    public function testReviewerCanReviewRecord(): void { $author=$this->user(1); $reviewer=$this->user(2); $record=$this->repo()->create($this->payload('QMS-3'),$author); $record=$this->repo()->submit($record,$author); $this->assertSame('reviewed',$this->repo()->review($record,$reviewer,'Reviewed')->status); }
    public function testApproverCanApproveRecord(): void { $author=$this->user(1); $approver=$this->user(2); $record=$this->repo()->create($this->payload('QMS-4'),$author); $record->status='reviewed';$record->save(); $this->assertSame('approved',$this->repo()->approve($record,$approver)->status); }
    public function testRecordPublishesWithImmutableSnapshot(): void
    {
        $author=$this->user(1); $publisher=$this->user(2); $record=$this->repo()->create($this->payload('QMS-5'),$author); $record->status='approved';$record->save();
        $published=$this->repo()->publish($record,$publisher); $version=$published->publishedVersion()->first(); $hash=$version->content_hash;
        $published->record_data=['qms_doc_title'=>'Changed after publish'];$published->save();
        $this->assertSame('Record 5',$version->fresh()->record_data_snapshot['qms_doc_title']); $this->assertSame($hash,$version->fresh()->content_hash); $this->assertNotEmpty($hash);
    }
    public function testProcessOwnerCanOnlySeeOwnRecords(): void
    {
        $owner=$this->user(10); $this->scopeOwner($owner->id,'D1');
        $one=$this->repo()->create($this->payload('QMS-D1',['common_department'=>'D1']),$this->user(11));
        $two=$this->repo()->create($this->payload('QMS-D2',['common_department'=>'D2']),$this->user(12));
        Gate::define('admin_iso_records_manage',fn($user)=>(int)$user->id!==$owner->id);
        Gate::define('admin_iso_records_review',fn()=>false); Gate::define('admin_iso_records_approve',fn()=>false); Gate::define('admin_iso_records_publish',fn()=>false);
        $keys=$this->repo()->getForUser($owner)->pluck('technical_key')->all(); $this->assertContains($one->technical_key,$keys); $this->assertNotContains($two->technical_key,$keys);
    }
    public function testImportRejectsWhenFailureRateExceeds10Percent(): void
    {
        Gate::define('admin_iso_records_import',fn()=>true); $field=new IsoCatalogField(['technical_key'=>'qms_doc_title','required_rule'=>'always']);$field->setRelation('validationRules',collect());$field->setRelation('dependencies',collect());
        $csv="technical_key,qms_doc_title\n"; for($i=0;$i<8;$i++) $csv.="QMS-{$i},Title {$i}\n"; $csv.="QMS-x,\nQMS-y,\n";
        $result=app(CatalogImportExportService::class)->import(\Illuminate\Http\UploadedFile::fake()->createWithContent('batch.csv',$csv),$this->user(1),[$field],'qms_test',fn()=>null);
        $this->assertTrue($result['rejected']); $this->assertSame(0,$result['imported']);
    }
    public function testImportGeneratesFailureReport(): void
    {
        Gate::define('admin_iso_records_import',fn()=>true); $field=new IsoCatalogField(['technical_key'=>'qms_doc_title','required_rule'=>'always']);$field->setRelation('validationRules',collect());$field->setRelation('dependencies',collect());
        $csv="technical_key,qms_doc_title\nQMS-1,\n"; $result=app(CatalogImportExportService::class)->import(\Illuminate\Http\UploadedFile::fake()->createWithContent('bad.csv',$csv),$this->user(1),[$field],'qms_test',fn()=>null);
        $this->assertStringContainsString('row_number,error',$result['failure_report_csv']);
    }
    public function testExportIncludesTechnicalKey(): void
    {
        $author=$this->user(1); $this->repo()->create($this->payload('QMS-EXPORT'),$author); $response=app(CatalogImportExportService::class)->export($this->repo()->getForUser($author),collect(),$author,'csv'); ob_start();$response->getCallback()();$body=ob_get_clean(); $this->assertStringContainsString('technical_key',$body);$this->assertStringContainsString('QMS-EXPORT',$body);
    }

    private function repo(): RecordRepository { return new RecordRepository(new RecordPolicy(),app(ValidationEngine::class)); }
    private function payload(string $key,array $extra=[]): array { return array_merge(['technical_key'=>$key,'module_id'=>$this->module->id,'standard_id'=>$this->standard->id,'edition_id'=>$this->edition->id,'record_data'=>['qms_doc_title'=>'Record '.substr($key,strrpos($key,'-')+1)]],$extra); }
    private function user(int $id): User { if(!DB::table('users')->where('id',$id)->exists()) DB::table('users')->insert(['id'=>$id]); return User::findOrFail($id); }
    private function scopeOwner(int $id,string $department): void { DB::table('iso_record_scope_assignments')->insert(['user_id'=>$id,'scope_type'=>'department','scope_ref'=>$department,'created_at'=>now(),'updated_at'=>now()]); }
}

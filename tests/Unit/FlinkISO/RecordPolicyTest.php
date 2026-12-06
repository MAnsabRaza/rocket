<?php
namespace Tests\Unit\FlinkISO;

use App\Models\FlinkISO\Record;
use App\Policies\RecordPolicy;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\FlinkISOTestCase;

class RecordPolicyTest extends FlinkISOTestCase
{
    protected function setUp(): void
    {
        parent::setUp(); config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']); DB::setDefaultConnection('sqlite'); DB::purge('sqlite'); DB::connection()->getPdo();
        Schema::create('iso_record_scope_assignments',function($t){$t->increments('id');$t->unsignedInteger('user_id');$t->string('scope_type');$t->string('scope_ref');});
    }
    public function testAdminCanViewAllRecords(): void { $u=$this->user(['admin_iso_records_list','admin_iso_records_manage','admin_iso_records_publish']); $this->assertTrue((new RecordPolicy())->view($u,new Record(['common_department'=>'other']))); }
    public function testQualityManagerCanViewAllRecords(): void { $u=$this->user(['admin_iso_records_list','admin_iso_records_manage','admin_iso_records_review']); $this->assertTrue((new RecordPolicy())->view($u,new Record(['common_department'=>'other']))); }
    public function testAuditorCanViewAllRecordsReadOnly(): void { $u=$this->user(['admin_iso_records_list','admin_iso_records_export']); $policy=new RecordPolicy(); $r=new Record(['common_department'=>'other']); $this->assertTrue($policy->view($u,$r)); $this->assertFalse($policy->update($u,$r)); }
    public function testProcessOwnerCanOnlyViewOwnDepartmentRecords(): void { $u=$this->owner(20,'department','D1'); $this->assertTrue((new RecordPolicy())->view($u,new Record(['common_department'=>'D1','common_process'=>'X']))); }
    public function testProcessOwnerCanOnlyViewOwnProcessRecords(): void { $u=$this->owner(21,'process','P1'); $this->assertTrue((new RecordPolicy())->view($u,new Record(['common_department'=>'D2','common_process'=>'P1']))); }
    public function testProcessOwnerCannotViewOtherDepartmentRecords(): void { $u=$this->owner(22,'department','D1'); $this->assertFalse((new RecordPolicy())->view($u,new Record(['common_department'=>'D2','common_process'=>'P2']))); }
    public function testCanApprove_respectsVR027(): void { $policy=new RecordPolicy(); $author=$this->user(['admin_iso_records_approve'],45); $record=new Record(['common_created_by'=>45]); $this->assertFalse($policy->approve($author,$record)); $other=$this->user(['admin_iso_records_approve'],46); $this->assertTrue($policy->approve($other,$record)); }
    public function testCanApprove_adminOverrideRequiresReason(): void { $u=$this->user(['admin_iso_records_approve','admin_iso_records_approve_override'],50); $r=new Record(['common_created_by'=>50]); $p=new RecordPolicy(); $this->assertFalse($p->approve($u,$r)); $this->assertTrue($p->approve($u,$r,'approved under documented exception')); }

    private function owner(int $id,string $type,string $ref): User { DB::table('iso_record_scope_assignments')->insert(['user_id'=>$id,'scope_type'=>$type,'scope_ref'=>$ref]); return $this->user(['admin_iso_records_list','admin_iso_records_manage','admin_iso_records_submit'],$id); }
    private function user(array $abilities,int $id=1): User
    {
        $u=Mockery::mock(User::class)->makePartial(); $u->setAttribute('id',$id);
        $u->shouldReceive('can')->andReturnUsing(fn($ability)=>in_array($ability,$abilities,true));
        return $u;
    }
}

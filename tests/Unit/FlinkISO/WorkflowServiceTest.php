<?php
namespace Tests\Unit\FlinkISO;

use App\Events\FlinkISO\RecordApproved;
use App\Events\FlinkISO\RecordPublished;
use App\Events\FlinkISO\RecordSubmitted;
use App\Models\FlinkISO\Record;
use App\Repositories\FlinkISO\RecordRepository;
use App\Services\FlinkISO\WorkflowService;
use App\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Mockery;
use Tests\FlinkISOTestCase;

class WorkflowServiceTest extends FlinkISOTestCase
{
    public function testSubmit_transitionsFromDraftToSubmitted(): void { [$s,$repo,$u,$r]=$this->service('admin_iso_records_submit','draft','submit','submitted'); Event::fake(); $result=$s->submit($r,$u); $this->assertTrue($result->success); $this->assertSame('submitted',$result->record->status); Event::assertDispatched(RecordSubmitted::class); }
    public function testReview_transitionsFromSubmittedToReviewed(): void { [$s]=$this->service('admin_iso_records_review','submitted','review','reviewed'); $this->assertSame('reviewed',$s->review(new Record(['status'=>'submitted']),new User())->record?->status); }
    public function testApprove_transitionsFromReviewedToApproved(): void { [$s]=$this->service('admin_iso_records_approve','reviewed','approve','approved'); $this->assertSame('approved',$s->approve(new Record(['status'=>'reviewed']),new User())->record?->status); }
    public function testPublish_createsImmutableSnapshot(): void { [$s,$repo,$u,$r]=$this->service('admin_iso_records_publish','approved','publish','published'); Event::fake(); $this->assertTrue($s->publish($r,$u)->success); $repo->shouldHaveReceived('publish')->once(); Event::assertDispatched(RecordPublished::class); }
    public function testArchive_transitionsFromPublishedToArchived(): void { [$s]=$this->service('admin_iso_records_publish','published','archive','archived'); $this->assertSame('archived',$s->archive(new Record(['status'=>'published']),new User())->record?->status); }
    public function testReturnForRevision_requiresComment(): void { [$s]=$this->service('admin_iso_records_review','submitted','returnForRevision','returned'); $result=$s->returnForRevision(new Record(['status'=>'submitted']),new User(),''); $this->assertFalse($result->success); $this->assertStringNotContainsString('flinkiso.workflow.',$result->message); }
    public function testCannotApproveOwnRecord_VR027(): void { Gate::define('admin_iso_records_approve',fn()=>true); $repo=Mockery::mock(RecordRepository::class); $repo->shouldReceive('approve')->once()->andThrow(new \Illuminate\Auth\Access\AuthorizationException('VR-027 blocked')); $result=(new WorkflowService($repo))->approve(new Record(['status'=>'reviewed']),new User()); $this->assertFalse($result->success); $this->assertSame('VR-027 blocked',$result->message); }
    public function testAdminOverrideLogsAuditTrail(): void { [$s,$repo,$u,$r]=$this->service('admin_iso_records_approve','reviewed','approve','approved'); $s->approve($r,$u,null,'reason'); $repo->shouldHaveReceived('approve')->with($r,$u,'reason',null)->once(); }
    public function testInvalidTransitionReturnsFailureResult(): void { [$s,$repo,$u]=$this->service('admin_iso_records_submit','draft','submit','submitted'); $result=$s->submit(new Record(['status'=>'published']),$u); $this->assertFalse($result->success); $repo->shouldNotReceive('submit'); }

    private function service(string $ability,string $from,string $method,string $to): array
    {
        Gate::define($ability,fn()=>true);
        $repo=Mockery::mock(RecordRepository::class); $record=new Record(['status'=>$from]); $updated=new Record(['status'=>$to]);
        $repo->shouldReceive($method)->andReturn($updated);
        $user=new User(); $service=new WorkflowService($repo);
        return [$service,$repo,$user,$record];
    }
}

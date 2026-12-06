<?php
namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait RecordSqlite
{
    use CatalogSqlite;

    protected function useIsoRecordSchema(): void
    {
        $this->useIsoCatalogSqlite();
        Schema::create('users',fn($t)=>$t->increments('id'));
        Schema::create('iso_records',function($t){$t->bigIncrements('id');$t->string('technical_key')->unique();$t->unsignedBigInteger('module_id');$t->unsignedBigInteger('standard_id');$t->unsignedBigInteger('edition_id');$t->string('status',24)->index();$t->string('common_department',64)->nullable()->index();$t->string('common_process',64)->nullable()->index();$t->unsignedInteger('common_responsible_person')->nullable();$t->unsignedInteger('common_created_by')->nullable();$t->unsignedInteger('common_approved_by')->nullable();$t->dateTime('common_created_date')->nullable();$t->date('common_effective_date')->nullable();$t->date('common_expiry_date')->nullable();$t->date('common_due_date')->nullable();$t->date('common_approval_date')->nullable();$t->string('common_version',20)->nullable();$t->string('common_risk_level',32)->nullable();$t->json('record_data');$t->unsignedBigInteger('current_version_id')->nullable();$t->unsignedBigInteger('published_version_id')->nullable();$t->timestamps();$t->softDeletes();});
        Schema::create('iso_record_versions',function($t){$t->bigIncrements('id');$t->unsignedBigInteger('record_id');$t->unsignedInteger('version_no');$t->string('status',24);$t->json('record_data_snapshot');$t->json('metadata_snapshot');$t->timestamp('published_at')->nullable();$t->unsignedInteger('published_by')->nullable();$t->string('content_hash',64)->nullable();$t->timestamps();$t->unique(['record_id','version_no']);});
        Schema::create('iso_record_audit_log',function($t){$t->bigIncrements('id');$t->unsignedBigInteger('record_id');$t->unsignedInteger('user_id')->nullable();$t->string('action',40);$t->string('old_status',24)->nullable();$t->string('new_status',24)->nullable();$t->text('comment')->nullable();$t->json('metadata')->nullable();$t->timestamps();});
        Schema::create('iso_record_scope_assignments',function($t){$t->bigIncrements('id');$t->unsignedInteger('user_id');$t->string('scope_type');$t->string('scope_ref');$t->timestamps();});
    }
}

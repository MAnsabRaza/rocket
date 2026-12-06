<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('iso_records', function (Blueprint $table) {
            foreach ([
                'uuid' => fn () => $table->uuid('uuid')->nullable()->unique(),
                'lineage_uuid' => fn () => $table->uuid('lineage_uuid')->nullable()->index(),
                'version' => fn () => $table->string('version', 20)->nullable(),
                'is_latest' => fn () => $table->boolean('is_latest')->default(true),
                'parent_record_id' => fn () => $table->unsignedBigInteger('parent_record_id')->nullable(),
                'organisation_id' => fn () => $table->unsignedBigInteger('organisation_id')->nullable()->index(),
                'catalog_version_id' => fn () => $table->unsignedBigInteger('catalog_version_id')->nullable(),
                'mapping_id' => fn () => $table->unsignedBigInteger('mapping_id')->nullable(),
                'common_status' => fn () => $table->string('common_status', 30)->default('draft')->index(),
                'common_review_date' => fn () => $table->date('common_review_date')->nullable(),
                'common_reviewed_by_id' => fn () => $table->unsignedInteger('common_reviewed_by_id')->nullable(),
                'common_responsible_person_id' => fn () => $table->unsignedInteger('common_responsible_person_id')->nullable(),
                'common_created_by_id' => fn () => $table->unsignedInteger('common_created_by_id')->nullable(),
                'common_approved_by_id' => fn () => $table->unsignedInteger('common_approved_by_id')->nullable(),
                'common_department_id' => fn () => $table->unsignedBigInteger('common_department_id')->nullable()->index(),
                'common_process_id' => fn () => $table->unsignedBigInteger('common_process_id')->nullable()->index(),
                'published_snapshot_id' => fn () => $table->unsignedBigInteger('published_snapshot_id')->nullable(),
                'archived_at' => fn () => $table->dateTime('archived_at')->nullable(),
            ] as $column => $definition) if (!Schema::hasColumn('iso_records', $column)) $definition();
            $table->unique(['lineage_uuid', 'version'], 'iso_records_lineage_version_uq');
        });

        Schema::create('iso_record_values', function (Blueprint $t) {
            $t->id(); $t->foreignId('record_id')->constrained('iso_records')->cascadeOnDelete();
            $t->foreignId('field_id')->constrained('iso_catalog_fields')->restrictOnDelete(); $t->string('technical_key',100);
            $t->string('value_string',500)->nullable(); $t->mediumText('value_text')->nullable(); $t->bigInteger('value_integer')->nullable();
            $t->decimal('value_decimal',20,6)->nullable(); $t->date('value_date')->nullable(); $t->dateTime('value_datetime')->nullable();
            $t->boolean('value_boolean')->nullable(); $t->json('value_json')->nullable(); $t->unsignedInteger('relation_user_id')->nullable();
            $t->unsignedBigInteger('relation_department_id')->nullable(); $t->unsignedBigInteger('relation_process_id')->nullable();
            $t->unique(['record_id','field_id']); $t->index(['field_id','value_date']); $t->index(['field_id','value_integer']);
            $t->index(['field_id','value_decimal']); $t->index('relation_department_id'); $t->index('relation_process_id');
            $t->index(['field_id','value_string'], 'iso_record_values_string_idx');
        });

        Schema::create('iso_record_attachments', function (Blueprint $t) {
            $t->id(); $t->foreignId('record_id')->constrained('iso_records')->cascadeOnDelete();
            $t->foreignId('field_id')->constrained('iso_catalog_fields')->restrictOnDelete(); $t->string('disk',30); $t->string('path',500);
            $t->string('original_name',255); $t->string('mime_type',150); $t->unsignedBigInteger('size_bytes');
            $t->unsignedInteger('uploaded_by')->nullable(); $t->foreign('uploaded_by')->references('id')->on('users')->nullOnDelete();
            $t->timestamp('created_at')->nullable(); $t->index(['record_id','field_id']);
        });
        Schema::create('iso_record_transitions', function (Blueprint $t) {
            $t->id(); $t->foreignId('record_id')->constrained('iso_records')->cascadeOnDelete(); $t->string('from_state',30)->nullable();
            $t->string('to_state',30); $t->unsignedInteger('actor_id')->nullable(); $t->foreign('actor_id')->references('id')->on('users')->nullOnDelete();
            $t->text('comment')->nullable(); $t->boolean('is_override')->default(false); $t->string('override_reason',500)->nullable();
            $t->timestamp('created_at')->nullable(); $t->index(['record_id','created_at']);
        });
        Schema::create('iso_audit_log', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('organisation_id')->nullable(); $t->unsignedInteger('actor_id')->nullable();
            $t->foreign('actor_id')->references('id')->on('users')->nullOnDelete(); $t->string('event',60);
            $t->string('auditable_type',100)->nullable(); $t->unsignedBigInteger('auditable_id')->nullable();
            $t->json('before_state')->nullable(); $t->json('after_state')->nullable(); $t->text('reason')->nullable();
            $t->string('ip',45)->nullable(); $t->timestamp('created_at')->nullable();
            $t->index(['auditable_type','auditable_id']); $t->index(['event','created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iso_audit_log'); Schema::dropIfExists('iso_record_transitions');
        Schema::dropIfExists('iso_record_attachments'); Schema::dropIfExists('iso_record_values');
        Schema::table('iso_records', function (Blueprint $t) {
            try { $t->dropUnique('iso_records_lineage_version_uq'); } catch (\Throwable $e) { /* Index may not exist on a partially applied install. */ }
            foreach (['uuid','lineage_uuid','version','is_latest','parent_record_id','organisation_id','catalog_version_id','mapping_id','common_status','common_review_date','common_reviewed_by_id','common_responsible_person_id','common_created_by_id','common_approved_by_id','common_department_id','common_process_id','published_snapshot_id','archived_at'] as $c) if (Schema::hasColumn('iso_records',$c)) $t->dropColumn($c);
        });
    }
};

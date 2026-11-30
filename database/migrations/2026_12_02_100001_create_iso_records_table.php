<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('iso_records', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('technical_key', 120)->unique();
            $table->foreignId('module_id')->constrained('iso_catalog_modules')->restrictOnDelete();
            $table->foreignId('standard_id')->constrained('iso_catalog_standards')->restrictOnDelete();
            $table->foreignId('edition_id')->constrained('iso_catalog_editions')->restrictOnDelete();
            $table->string('status', 24)->default('draft')->index();
            // FlinkISO legacy DB uses a separate connection, so department/process IDs cannot have local FKs.
            $table->string('common_department', 64)->nullable()->index();
            $table->string('common_process', 64)->nullable()->index();
            $table->unsignedInteger('common_responsible_person')->nullable();
            $table->unsignedInteger('common_created_by')->nullable();
            $table->unsignedInteger('common_approved_by')->nullable();
            $table->dateTime('common_created_date')->nullable();
            $table->date('common_effective_date')->nullable();
            $table->date('common_expiry_date')->nullable();
            $table->date('common_due_date')->nullable();
            $table->date('common_approval_date')->nullable();
            $table->string('common_version', 20)->nullable();
            $table->string('common_risk_level', 32)->nullable();
            $table->json('record_data')->comment('Dynamic module fields keyed by the frozen catalog technical_key.');
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->unsignedBigInteger('published_version_id')->nullable();
            $table->timestamps(); $table->softDeletes();
            $table->index(['module_id', 'status'], 'iso_records_module_status_idx');
            $table->index(['standard_id', 'edition_id', 'status'], 'iso_records_standard_edition_status_idx');
            $table->index(['common_created_by', 'status'], 'iso_records_author_status_idx');
            $table->foreign('common_responsible_person')->references('id')->on('users')->nullOnDelete();
            $table->foreign('common_created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('common_approved_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('iso_record_scope_assignments', function (Blueprint $table) {
            $table->bigIncrements('id'); $table->unsignedInteger('user_id');
            $table->enum('scope_type', ['department', 'process']); $table->string('scope_ref', 64);
            $table->timestamps(); $table->unique(['user_id', 'scope_type', 'scope_ref'], 'iso_record_scope_unique');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['scope_type', 'scope_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iso_record_scope_assignments'); Schema::dropIfExists('iso_records');
    }
};

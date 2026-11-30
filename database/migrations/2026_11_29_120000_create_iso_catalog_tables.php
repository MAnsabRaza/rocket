<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('iso_catalog_standards', function (Blueprint $table) {
            $table->id(); $table->string('code', 32)->unique(); $table->string('title', 190);
            $table->boolean('is_active')->default(true); $table->timestamps();
        });
        Schema::create('iso_catalog_editions', function (Blueprint $table) {
            $table->id(); $table->foreignId('standard_id')->constrained('iso_catalog_standards')->cascadeOnDelete();
            $table->unsignedSmallInteger('version_year'); $table->date('published_date')->nullable(); $table->string('status', 24)->default('active');
            $table->timestamps(); $table->unique(['standard_id', 'version_year']);
        });
        Schema::create('iso_catalog_modules', function (Blueprint $table) {
            $table->id(); $table->string('technical_key', 100)->unique(); $table->json('name'); $table->json('description')->nullable(); $table->boolean('is_active')->default(true); $table->timestamps();
        });
        Schema::create('iso_catalog_clauses', function (Blueprint $table) {
            $table->id(); $table->foreignId('edition_id')->constrained('iso_catalog_editions')->cascadeOnDelete();
            $table->string('clause_number', 32); $table->json('title')->nullable(); $table->string('structure_verified_status', 32)->default('unverified'); $table->timestamps();
            $table->unique(['edition_id', 'clause_number']);
        });
        Schema::create('iso_catalog_field_groups', function (Blueprint $table) {
            $table->id(); $table->string('technical_key', 100)->unique(); $table->foreignId('module_id')->nullable()->constrained('iso_catalog_modules')->nullOnDelete();
            $table->json('name'); $table->unsignedInteger('display_order')->default(0); $table->timestamps();
        });
        Schema::create('iso_catalog_fields', function (Blueprint $table) {
            $table->id(); $table->string('technical_key', 120)->unique(); $table->string('label_key', 190);
            $table->foreignId('field_group_id')->nullable()->constrained('iso_catalog_field_groups')->nullOnDelete();
            $table->string('data_type', 64); $table->string('required_rule', 32)->default('optional'); $table->text('required_condition')->nullable();
            $table->json('validation_parameters')->nullable()->comment('Dynamic validation metadata; interpreted by the M12 rule engine, never executable PHP.');
            $table->string('reusable_scope', 32)->default('module'); $table->json('locale_coverage')->nullable()->comment('Supported label locales; en/el are LTR, ar/ur are RTL.');
            $table->string('status', 24)->default('proposed'); $table->string('label_en')->nullable(); $table->string('module_key', 100)->nullable();
            $table->string('standard_code', 32)->nullable(); $table->string('edition_applicability', 190)->nullable(); $table->string('lookup_key', 100)->nullable();
            $table->string('legacy_key', 120)->nullable(); $table->string('clause_verification', 32)->nullable(); $table->string('verification_level', 32)->nullable();
            $table->string('permission_family', 64)->nullable(); $table->string('edit_permission', 100)->nullable(); $table->string('record_scope_rule', 190)->nullable();
            $table->text('report_usage')->nullable(); $table->string('greek_key', 190)->nullable(); $table->string('help_key', 190)->nullable();
            $table->string('greek_coverage', 64)->nullable(); $table->text('notes')->nullable(); $table->unsignedInteger('display_order')->default(0); $table->timestamps();
            $table->index(['module_key', 'status']); $table->index(['standard_code', 'status']);
        });
        Schema::create('iso_catalog_lookups', function (Blueprint $table) {
            $table->id(); $table->string('technical_key', 100)->unique(); $table->json('label_key'); $table->unsignedInteger('version')->default(1);
            $table->boolean('is_active')->default(true); $table->timestamps();
        });
        Schema::create('iso_catalog_lookup_values', function (Blueprint $table) {
            $table->id(); $table->foreignId('lookup_id')->constrained('iso_catalog_lookups')->cascadeOnDelete(); $table->string('value_key', 100);
            $table->json('label_key'); $table->unsignedInteger('sort_order')->default(0); $table->boolean('is_active')->default(true); $table->timestamps();
            $table->unique(['lookup_id', 'value_key']);
        });
        Schema::create('iso_catalog_validation_rules', function (Blueprint $table) {
            $table->id(); $table->string('rule_id', 32)->unique(); $table->string('rule_type', 64); $table->text('description')->nullable();
            $table->string('default_message_key', 190)->nullable(); $table->json('parameters')->nullable()->comment('Declarative parameter schema consumed by the future validation engine.');
            $table->string('status', 24)->default('active'); $table->timestamps();
        });
        Schema::create('iso_catalog_field_editions', function (Blueprint $table) {
            $table->foreignId('field_id')->constrained('iso_catalog_fields')->cascadeOnDelete(); $table->foreignId('edition_id')->constrained('iso_catalog_editions')->cascadeOnDelete();
            $table->primary(['field_id', 'edition_id']);
        });
        Schema::create('iso_catalog_field_clauses', function (Blueprint $table) {
            $table->foreignId('field_id')->constrained('iso_catalog_fields')->cascadeOnDelete(); $table->foreignId('clause_id')->constrained('iso_catalog_clauses')->cascadeOnDelete();
            $table->primary(['field_id', 'clause_id']);
        });
        Schema::create('iso_catalog_field_validation_rules', function (Blueprint $table) {
            $table->foreignId('field_id')->constrained('iso_catalog_fields')->cascadeOnDelete(); $table->foreignId('validation_rule_id')->constrained('iso_catalog_validation_rules')->cascadeOnDelete();
            $table->json('parameters')->nullable(); $table->primary(['field_id', 'validation_rule_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iso_catalog_field_validation_rules'); Schema::dropIfExists('iso_catalog_field_clauses');
        Schema::dropIfExists('iso_catalog_field_editions'); Schema::dropIfExists('iso_catalog_lookup_values');
        Schema::dropIfExists('iso_catalog_validation_rules'); Schema::dropIfExists('iso_catalog_fields');
        Schema::dropIfExists('iso_catalog_field_groups'); Schema::dropIfExists('iso_catalog_clauses');
        Schema::dropIfExists('iso_catalog_lookups'); Schema::dropIfExists('iso_catalog_modules');
        Schema::dropIfExists('iso_catalog_editions'); Schema::dropIfExists('iso_catalog_standards');
    }
};

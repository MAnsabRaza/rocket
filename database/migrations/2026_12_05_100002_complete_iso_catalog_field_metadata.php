<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('iso_catalog_fields', function (Blueprint $t) {
            $columns = [
                'display_order' => fn () => $t->unsignedInteger('display_order')->default(0),
                'label_en' => fn () => $t->string('label_en',255)->nullable(),
                'help_key' => fn () => $t->string('help_key',150)->nullable(),
                'help_source_en' => fn () => $t->text('help_source_en')->nullable(),
                'default_value' => fn () => $t->text('default_value')->nullable(),
                'editable' => fn () => $t->boolean('editable')->default(true),
                'visibility_rule' => fn () => $t->string('visibility_rule',255)->nullable(),
                'lookup_source' => fn () => $t->string('lookup_source',60)->nullable(),
                'lookup_set_id' => fn () => $t->unsignedBigInteger('lookup_set_id')->nullable(),
                'standard_id' => fn () => $t->unsignedBigInteger('standard_id')->nullable(),
                'reporting_meta' => fn () => $t->json('reporting_meta')->nullable(),
                'import_export_key' => fn () => $t->string('import_export_key',100)->nullable()->unique(),
                'version' => fn () => $t->unsignedInteger('version')->default(1),
                'audit_required' => fn () => $t->boolean('audit_required')->default(true),
                'introduced_in_version_id' => fn () => $t->unsignedBigInteger('introduced_in_version_id')->nullable(),
                'write_policy' => fn () => $t->string('write_policy',20)->default('ordinary'),
                'import_api_rule' => fn () => $t->string('import_api_rule',32)->default('validate_as_user_input'),
                'retired_at' => fn () => $t->timestamp('retired_at')->nullable(),
                'created_by' => fn () => $t->unsignedInteger('created_by')->nullable(),
                'updated_by' => fn () => $t->unsignedInteger('updated_by')->nullable(),
            ];
            foreach ($columns as $name => $add) if (!Schema::hasColumn('iso_catalog_fields',$name)) $add();
        });
        if (!Schema::hasTable('iso_catalog_lookup_sets')) Schema::create('iso_catalog_lookup_sets', function (Blueprint $t) {
            $t->id(); $t->string('set_key',60)->unique(); $t->string('label_en',255); $t->string('label_key',150);
            $t->unsignedInteger('version')->default(1); $t->boolean('is_active')->default(true); $t->timestamps();
        });
        if (!Schema::hasTable('iso_catalog_json_schemas')) Schema::create('iso_catalog_json_schemas', function (Blueprint $t) {
            $t->id(); $t->string('schema_key',60)->unique(); $t->unsignedBigInteger('field_id')->nullable()->unique();
            $t->string('version',10); $t->string('urn',150)->nullable(); $t->json('schema'); $t->string('status',20)->default('active'); $t->timestamps();
            $t->foreign('field_id')->references('id')->on('iso_catalog_fields')->nullOnDelete();
        });
        if (!Schema::hasTable('iso_catalog_mappings')) Schema::create('iso_catalog_mappings', function (Blueprint $t) {
            $t->id(); $t->string('mapping_key',100)->unique(); $t->unsignedBigInteger('standard_id')->nullable();
            $t->unsignedBigInteger('edition_id')->nullable(); $t->unsignedBigInteger('module_id')->nullable();
            $t->unsignedBigInteger('field_group_id')->nullable(); $t->timestamps();
        });
        if (!Schema::hasTable('iso_catalog_mapping_clauses')) Schema::create('iso_catalog_mapping_clauses', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('mapping_id'); $t->unsignedBigInteger('clause_id'); $t->string('relationship',20)->default('primary');
            $t->timestamps(); $t->unique(['mapping_id','clause_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iso_catalog_mapping_clauses'); Schema::dropIfExists('iso_catalog_mappings');
        Schema::dropIfExists('iso_catalog_json_schemas'); Schema::dropIfExists('iso_catalog_lookup_sets');
        Schema::table('iso_catalog_fields', function (Blueprint $t) {
            // display_order / label_en / help_key belong to the 2026_11_29
            // foundation migration and must survive an M12.1-only rollback.
            foreach (['help_source_en','default_value','editable','visibility_rule','lookup_source','lookup_set_id','standard_id','reporting_meta','import_export_key','version','audit_required','introduced_in_version_id','write_policy','import_api_rule','retired_at','created_by','updated_by'] as $c) if (Schema::hasColumn('iso_catalog_fields',$c)) $t->dropColumn($c);
        });
    }
};

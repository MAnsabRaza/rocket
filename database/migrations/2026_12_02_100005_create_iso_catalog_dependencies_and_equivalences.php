<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('iso_catalog_fields', function (Blueprint $table) {
            $table->string('relation_target', 32)->nullable()->after('lookup_key');
            $table->boolean('rtl_rendering')->default(false)->after('locale_coverage');
        });
        Schema::create('iso_catalog_clause_equivalences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_clause_id')->constrained('iso_catalog_clauses')->cascadeOnDelete();
            $table->foreignId('target_clause_id')->constrained('iso_catalog_clauses')->cascadeOnDelete();
            $table->string('equivalence_type', 32)->default('equivalent');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['source_clause_id', 'target_clause_id'], 'iso_clause_equiv_pair_uq');
            $table->index(['target_clause_id', 'equivalence_type'], 'iso_clause_equiv_target_type_idx');
        });

        Schema::create('iso_catalog_field_dependencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('field_id')->constrained('iso_catalog_fields')->cascadeOnDelete();
            $table->foreignId('depends_on_field_id')->constrained('iso_catalog_fields')->cascadeOnDelete();
            $table->string('dependency_type', 32)->default('required_when');
            $table->string('expression', 255);
            $table->json('parameters')->nullable();
            $table->timestamps();
            $table->unique(['field_id', 'depends_on_field_id', 'dependency_type'], 'iso_field_dependency_uq');
            $table->index('depends_on_field_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iso_catalog_field_dependencies');
        Schema::dropIfExists('iso_catalog_clause_equivalences');
        Schema::table('iso_catalog_fields', function (Blueprint $table) {
            $table->dropColumn(['relation_target', 'rtl_rendering']);
        });
    }
};

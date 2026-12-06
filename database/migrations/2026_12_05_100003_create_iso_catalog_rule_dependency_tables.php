<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('iso_catalog_field_rules',function(Blueprint $t){$t->id();$t->foreignId('field_id')->constrained('iso_catalog_fields')->cascadeOnDelete();$t->foreignId('rule_id')->constrained('iso_catalog_validation_rules')->restrictOnDelete();$t->json('parameters')->nullable();$t->unsignedInteger('sort_order')->default(0);$t->timestamps();$t->unique(['field_id','rule_id']);});
  Schema::create('iso_catalog_dependencies',function(Blueprint $t){$t->id();$t->string('dependency_key',60)->unique();$t->foreignId('source_field_id')->constrained('iso_catalog_fields')->restrictOnDelete();$t->foreignId('target_field_id')->nullable()->constrained('iso_catalog_fields')->nullOnDelete();$t->string('condition_expression',255);$t->enum('action',['show','hide','require','optional','enable','disable']);$t->json('parameters')->nullable();$t->string('status',20)->default('active');$t->timestamps();});
 } public function down(): void {Schema::dropIfExists('iso_catalog_dependencies');Schema::dropIfExists('iso_catalog_field_rules');}
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('iso_catalog_versions', function (Blueprint $table) {
            $table->bigIncrements('id'); $table->foreignId('standard_id')->constrained('iso_catalog_standards')->restrictOnDelete();
            $table->unsignedInteger('version_no'); $table->string('status', 24)->default('draft')->index();
            $table->json('snapshot'); $table->char('content_hash', 64)->nullable();
            $table->unsignedInteger('created_by')->nullable(); $table->unsignedInteger('published_by')->nullable();
            $table->unsignedInteger('confirmed_by')->nullable(); $table->timestamp('published_at')->nullable(); $table->timestamps();
            $table->unique(['standard_id', 'version_no']);
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('published_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('confirmed_by')->references('id')->on('users')->nullOnDelete();
        });
    }
    public function down(): void { Schema::dropIfExists('iso_catalog_versions'); }
};

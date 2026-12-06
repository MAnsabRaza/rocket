<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('iso_record_versions', function (Blueprint $table) {
            $table->bigIncrements('id'); $table->foreignId('record_id')->constrained('iso_records')->cascadeOnDelete();
            $table->unsignedInteger('version_no'); $table->string('status', 24)->index();
            $table->json('record_data_snapshot'); $table->json('metadata_snapshot');
            $table->timestamp('published_at')->nullable(); $table->unsignedInteger('published_by')->nullable();
            $table->char('content_hash', 64)->nullable(); $table->timestamps();
            $table->unique(['record_id', 'version_no']);
            $table->foreign('published_by')->references('id')->on('users')->nullOnDelete();
        });
        Schema::table('iso_records', function (Blueprint $table) {
            $table->foreign('current_version_id')->references('id')->on('iso_record_versions')->nullOnDelete();
            $table->foreign('published_version_id')->references('id')->on('iso_record_versions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('iso_records', function (Blueprint $table) {
            $table->dropForeign(['current_version_id']); $table->dropForeign(['published_version_id']);
        });
        Schema::dropIfExists('iso_record_versions');
    }
};

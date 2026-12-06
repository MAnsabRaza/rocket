<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M12.8 review workflow storage. Additive only: existing catalog tables are
 * untouched. Quality Managers record comments/returns against a draft version.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('iso_catalog_version_comments')) return;

        Schema::create('iso_catalog_version_comments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('version_id')->constrained('iso_catalog_versions')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('action', 20)->default('comment'); // comment|return
            $table->text('comment');
            $table->timestamps();
            $table->index(['version_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iso_catalog_version_comments');
    }
};

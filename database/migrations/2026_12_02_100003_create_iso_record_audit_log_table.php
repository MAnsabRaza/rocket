<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('iso_record_audit_log', function (Blueprint $table) {
            $table->bigIncrements('id'); $table->foreignId('record_id')->constrained('iso_records')->cascadeOnDelete();
            $table->unsignedInteger('user_id')->nullable(); $table->string('action', 40);
            $table->string('old_status', 24)->nullable(); $table->string('new_status', 24)->nullable();
            $table->text('comment')->nullable(); $table->json('metadata')->nullable(); $table->timestamps();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['record_id', 'created_at']); $table->index(['action', 'created_at']);
        });
    }

    public function down(): void { Schema::dropIfExists('iso_record_audit_log'); }
};

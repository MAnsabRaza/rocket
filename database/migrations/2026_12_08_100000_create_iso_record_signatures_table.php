<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('iso_record_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->constrained('iso_records')->cascadeOnDelete();
            $table->string('signatory_name');
            $table->string('signatory_title')->nullable();
            $table->date('signature_date');
            $table->string('signature_image_path')->nullable();
            $table->timestamps();
            $table->index(['record_id', 'signature_date'], 'iso_record_signatures_record_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iso_record_signatures');
    }
};

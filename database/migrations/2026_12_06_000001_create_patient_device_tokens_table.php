<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_device_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('personal_access_token_id')
                ->nullable()
                ->constrained('personal_access_tokens')
                ->cascadeOnDelete();
            $table->string('fcm_token', 255)->unique();
            $table->string('device_name', 100)->nullable();
            $table->timestamps();

            $table->index(['patient_id', 'personal_access_token_id'], 'pdt_patient_access_token_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_device_tokens');
    }
};

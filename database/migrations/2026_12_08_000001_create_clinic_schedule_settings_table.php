<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_schedule_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedTinyInteger('day_of_week')->unique(); // 0=Minggu .. 6=Sabtu
            $table->boolean('is_open')->default(true);
            $table->string('open_time', 5)->default('08:00');
            $table->string('close_time', 5)->default('20:00');
            $table->unsignedSmallInteger('slot_duration_minutes')->default(60);
            $table->json('excluded_slots')->nullable();
            $table->json('custom_slots')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_schedule_settings');
    }
};

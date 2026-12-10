<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            if (! Schema::hasColumn('appointments', 'reminder_h1_sent_at')) {
                $table->timestamp('reminder_h1_sent_at')->nullable()->after('notes');
            }
            if (! Schema::hasColumn('appointments', 'reminder_2h_sent_at')) {
                $table->timestamp('reminder_2h_sent_at')->nullable()->after('reminder_h1_sent_at');
            }
        });

        if (DB::getDriverName() === 'mysql') {
            $exists = DB::selectOne(
                "SHOW INDEX FROM appointments WHERE Key_name = 'appointments_status_date_idx'"
            );
            if (! $exists) {
                DB::statement('ALTER TABLE appointments ADD INDEX appointments_status_date_idx (status(50), appointment_date)');
            }
        } else {
            Schema::table('appointments', function (Blueprint $table) {
                $table->index(['status', 'appointment_date'], 'appointments_status_date_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('appointments_status_date_idx');
            $table->dropColumn(['reminder_h1_sent_at', 'reminder_2h_sent_at']);
        });
    }
};

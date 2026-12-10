<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        if (! Schema::hasColumn('payments', 'appointment_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->foreignUuid('appointment_id')->nullable()->after('invoice_number');
            });
        }

        if (Schema::hasColumn('payments', 'therapy_session_id') && DB::getDriverName() === 'mysql') {
            $col = DB::selectOne(
                'SELECT IS_NULLABLE, COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['payments', 'therapy_session_id']
            );

            if ($col && $col->IS_NULLABLE === 'NO') {
                DB::statement("ALTER TABLE payments MODIFY COLUMN therapy_session_id {$col->COLUMN_TYPE} NULL");
            }
        }
    }

    public function down(): void
    {
        // Pertahankan kolom nullable agar data pembayaran tanpa sesi terapi tidak rusak.
    }
};

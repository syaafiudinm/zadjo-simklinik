<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alasan pasien `ihs_pending` belum punya nomor IHS (S2-04). Retry terjadwal
 * (S2-08) membaca kolom ini untuk memisahkan yang cukup dicoba ulang dari
 * yang perlu ditinjau petugas — nama tidak cocok atau NIK ambigu tidak
 * selesai dengan mencoba lagi.
 *
 * Migrasi terpisah, bukan menyunting create_patients: tabel itu sudah ada di
 * database klinik pengembangan (ARCHITECTURE §7.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->string('ihs_pending_reason', 24)->nullable()->after('ihs_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropColumn('ihs_pending_reason');
        });
    }
};

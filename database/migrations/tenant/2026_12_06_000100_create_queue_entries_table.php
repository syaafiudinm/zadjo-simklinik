<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor antrian per poli per hari (M2, S2-06).
 *
 * Riwayat kunjungan: tanpa hard delete (ClinicalModel, dan tanpa DELETE di
 * database_grants). Nomor yang batal tetap tercatat, supaya "A-007 hari itu
 * siapa?" selalu bisa dijawab.
 *
 * `queue_date` adalah tanggal menurut jam dinding KLINIK, bukan UTC server
 * (ARCHITECTURE §7.6) — antrian pukul 00.30 WITA milik hari baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queue_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->date('queue_date');
            $table->foreignId('polyclinic_id')->constrained('polyclinics')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('display_code', 16);

            $table->foreignUuid('patient_id')->constrained('patients')->restrictOnDelete();
            // none | elderly | pregnant | disability | emergency
            $table->string('priority', 16)->default('none');
            // waiting | called | serving | done | cancelled | no_show
            $table->string('status', 16)->default('waiting');

            $table->timestamp('called_at')->nullable();
            $table->unsignedSmallInteger('call_count')->default(0);
            $table->timestamp('serving_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('handled_by')->nullable();
            $table->timestamps();

            // Penjaga terakhir kalau penghitung pernah salah: dua nomor sama
            // di poli yang sama pada hari yang sama ditolak database.
            $table->unique(['queue_date', 'polyclinic_id', 'number']);
            // Layar petugas & display: antrian satu poli hari ini per status.
            $table->index(['queue_date', 'polyclinic_id', 'status']);
            // Riwayat antrian di detail pasien, dan cek tiket ganda.
            $table->index(['patient_id', 'queue_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_entries');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persetujuan pasien atas pemrosesan data kesehatannya (FR-M1.8, UU PDP).
 *
 * Append-only: hak user runtime hanya SELECT dan INSERT. Penarikan atau
 * pembaruan persetujuan adalah baris BARU, supaya selalu bisa dijawab
 * "pada tanggal X, pasien menyetujui teks versi berapa, dengan cara apa".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('patient_id')->constrained('patients')->restrictOnDelete();
            $table->string('text_version', 32);
            // signature | initial | verbal_witnessed
            $table->string('method', 24);
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamp('recorded_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['patient_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_consents');
    }
};

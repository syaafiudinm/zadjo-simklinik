<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identitas pasien (M1). Data klinis: tanpa hard delete (FR-M22.4) — model
 * ClinicalModel, dan user MySQL runtime tidak punya hak DELETE atas tabel ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('medical_record_number', 32)->unique();

            // NIK boleh kosong untuk pasien tanpa identitas (FR-M1.4), tapi
            // kalau ada harus unik di klinik ini (FR-M1.6).
            $table->char('nik', 16)->nullable()->unique();
            // verified | ihs_pending | temporary
            $table->string('identity_status', 16)->index();
            $table->string('ihs_number', 32)->nullable()->index();
            $table->timestamp('ihs_checked_at')->nullable();
            $table->unsignedSmallInteger('ihs_attempts')->default(0);
            $table->string('temporary_reason')->nullable();

            $table->string('name');
            $table->date('birth_date');
            $table->string('sex', 8);
            // Pembeda pasien bernama dan bertanggal lahir sama (FR-M1.6).
            $table->string('mother_name')->nullable();
            $table->text('address')->nullable();
            $table->string('phone', 32)->nullable();

            $table->timestamps();

            // Pencarian (target < 500 ms, PRD §8.1) dan deteksi duplikat.
            $table->index(['name', 'birth_date']);
            $table->index('birth_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patients');
    }
};

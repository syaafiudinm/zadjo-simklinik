<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penghitung bernama untuk nomor yang harus unik dan berurutan walaupun dua
 * petugas menyimpan bersamaan: nomor rekam medis (FR-M1.5), dan nanti nomor
 * antrian per poli per hari (FR-M2.1). Lihat App\Support\Sequence.
 *
 * Hak user runtime: SELECT, INSERT, UPDATE — penghitung tidak pernah dihapus,
 * supaya nomor yang sudah terbit tidak pernah terbit ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $table) {
            $table->string('name', 100)->primary();
            $table->unsignedBigInteger('value');
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
    }
};

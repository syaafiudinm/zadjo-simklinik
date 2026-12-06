<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Layar ruang tunggu (S2-09, FR-M2.3). Satu baris per TV/komputer display,
 * dibuka tanpa login staf lewat token. Yang disimpan hanya hash SHA-256
 * token-nya; token utuh ditampilkan sekali saat dibuat.
 *
 * Dicabut, bukan dihapus: jejak siapa membuat dan mencabut tetap ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queue_displays', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->char('token_hash', 64)->unique();
            // null = semua poli aktif.
            $table->json('polyclinic_ids')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_displays');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Arsip setiap panggilan ke SATUSEHAT (PRD §5.3): bukti pengiriman saat
 * sengketa dan bahan debugging. Retensi 90 hari.
 *
 * Di database KLINIK, bukan pusat — isinya menyangkut pasien, jadi ikut
 * terisolasi, ikut ekspor `tenant:delete`, dan tidak terbaca vendor.
 *
 * Hak user runtime: SELECT, INSERT, DELETE (config/simklinik.php). Tanpa
 * UPDATE: arsip tidak pernah diubah. DELETE hanya untuk pemangkasan retensi
 * (`satusehat:prune-archives`) — ini bukan rekam medis.
 *
 * Tidak ada header yang disimpan: header permintaan memuat token Bearer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satusehat_payload_archives', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at', 6)->index();
            $table->string('environment', 16);
            $table->string('method', 8);
            $table->string('resource_type', 64)->nullable();
            // Path + query yang sudah disamarkan pemanggil (mis. NIK).
            $table->string('url', 1024);

            $table->unsignedSmallInteger('http_status')->nullable();
            // success | client_error | server_error | unreachable
            $table->string('outcome', 16);
            $table->unsignedInteger('duration_ms');
            $table->unsignedTinyInteger('attempts')->default(1);

            $table->json('request_body')->nullable();
            $table->json('response_body')->nullable();
            // Pengganti badan respons yang sengaja tidak disimpan, mis. jumlah
            // hasil pencarian NIK sebelum pasien memberi persetujuan.
            $table->json('response_summary')->nullable();
            $table->text('error')->nullable();

            $table->string('channel', 16);
            $table->unsignedBigInteger('initiated_by')->nullable();
            $table->uuid('request_id')->nullable();

            $table->index(['resource_type', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('satusehat_payload_archives');
    }
};

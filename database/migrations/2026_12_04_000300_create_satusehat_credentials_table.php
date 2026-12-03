<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kredensial SATUSEHAT per klinik per environment (FR-M0.1).
 *
 * Di database PUSAT, bukan di database klinik: worker dan panel vendor perlu
 * tahu klinik mana yang sudah terhubung tanpa membuka database klinik, dan
 * PRD §5.1 menempatkan kredensial integrasi di pusat. Secret dienkripsi
 * dengan APP_KEY, yang hidup di environment — dump database saja tidak cukup
 * untuk membukanya (PRD §8.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satusehat_credentials', function (Blueprint $table) {
            $table->id();
            $table->uuid('tenant_id');
            $table->string('environment', 16);

            $table->string('organization_id', 64);
            $table->string('client_id');
            // Ciphertext Laravel jauh lebih panjang dari plaintext-nya.
            $table->text('client_secret');

            // Hasil "Uji koneksi" terakhir.
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_error')->nullable();

            $table->timestamps();

            $table->unique(['tenant_id', 'environment']);
            $table->foreign('tenant_id')->references('id')->on('tenants')
                ->cascadeOnUpdate()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('satusehat_credentials');
    }
};

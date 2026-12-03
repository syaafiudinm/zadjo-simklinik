<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jejak tindakan operator vendor: login, pembuatan klinik, perubahan status.
 *
 * Terpisah dari `audit_logs` milik tenant. Jejak klinik hidup di database
 * klinik dan tidak terbaca vendor (catatan keputusan #15); jejak vendor hidup
 * di pusat karena tindakannya terjadi di registry pusat — dan karena klinik
 * yang ditangguhkan tetap berhak tahu kapan dan oleh siapa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at', 6)->index();
            $table->string('event', 48)->index();

            // Tanpa foreign key: jejak harus bertahan setelah operator atau
            // tenantnya dihapus. Label menyimpan identitas yang terbaca.
            $table->unsignedBigInteger('vendor_user_id')->nullable()->index();
            $table->string('actor_label')->nullable();
            $table->uuid('tenant_id')->nullable()->index();
            $table->string('tenant_label')->nullable();

            $table->json('context')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('request_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_activity_logs');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Akun operator vendor untuk panel admin (S1-10).
 *
 * Sengaja tabel terpisah dari `users` milik tenant, dan tinggal di database
 * pusat. Staf klinik tidak pernah bisa masuk ke panel vendor dengan akunnya,
 * dan operator vendor tidak punya akun di database klinik mana pun — PRD §4.2:
 * vendor adalah Prosesor, bukan Pengendali data pasien.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_users');
    }
};

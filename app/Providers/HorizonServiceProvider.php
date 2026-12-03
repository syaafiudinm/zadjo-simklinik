<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\VendorUser;
use Illuminate\Http\Request;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        // ⏳ Notifikasi job gagal ke operator belum dikonfigurasi (ARCHITECTURE §20).
    }

    /**
     * Mengganti gate bawaan Horizon, yang membuka dashboard tanpa syarat di
     * lingkungan `local`. Hanya operator vendor yang login yang boleh masuk,
     * di semua lingkungan.
     *
     * Middleware `auth:vendor` di config/horizon.php sudah menolak tamu lebih
     * dulu. Gate ini lapis cadangannya: kalau middleware itu suatu hari
     * tercabut dari konfigurasi, dashboard tetap tertutup — bukan terbuka.
     */
    protected function authorization(): void
    {
        Horizon::auth(fn (Request $request) => $request->user('vendor') instanceof VendorUser);
    }

    protected function gate(): void
    {
        // Tidak dipakai: lihat authorization().
    }
}

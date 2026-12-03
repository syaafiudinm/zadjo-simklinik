<?php

declare(strict_types=1);

use App\Http\Middleware\PreventAccessFromTenantDomains;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Rute Pusat — landing
|--------------------------------------------------------------------------
|
| Dilayani dari domain yang terdaftar di `tenancy.central_domains`. Tidak boleh
| ada satu pun rute di sini yang menyentuh data klinis: koneksi default di
| konteks ini adalah database pusat, dan memang harus tetap begitu.
|
| Panel vendor punya berkasnya sendiri (routes/vendor.php), terikat ke host
| admin. Landing page ini publik, jadi tidak menampilkan daftar klinik —
| siapa saja klien kita bukan informasi untuk umum.
|
*/

Route::middleware(['web', PreventAccessFromTenantDomains::class])->group(function () {
    Route::get('/', fn () => Inertia::render('Central/Home'))->name('central.home');
});

<?php

declare(strict_types=1);

use App\Http\Controllers\Vendor\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Vendor\TenantController;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Middleware\ScopeSessionToCentral;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rute Panel Vendor — admin.<domain-pusat>
|--------------------------------------------------------------------------
|
| Registry klinik untuk operator vendor (S1-10). Dibatasi ke satu host
| (`simklinik.vendor.domain`), sama dengan dashboard Horizon, sehingga:
|
| - tidak pernah terjawab di subdomain klinik — host `admin` dikeluarkan dari
|   pola rute tenant, dan host klinik tidak cocok dengan host ini;
| - tidak terjawab di landing page pusat (`simklinik.id/tenants` → 404).
|
| Panel ini hanya membaca dan menulis database PUSAT. Tidak ada satu pun rute
| di sini yang menginisialisasi tenancy atau membaca data klinis.
|
*/

Route::domain(config('simklinik.vendor.domain'))
    ->middleware(['web', ScopeSessionToCentral::class])
    ->name('vendor.')
    ->group(function () {
        Route::middleware('guest:vendor')->group(function () {
            Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
            Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
        });

        Route::middleware(['auth:vendor', EnforceIdleTimeout::class.':vendor'])->group(function () {
            Route::redirect('/', '/tenants')->name('home');

            // Path sama dengan aplikasi klinik, supaya useIdleLogout di
            // frontend bekerja tanpa tahu sedang di panel mana.
            Route::get('/session/heartbeat', fn () => response()->noContent())->name('session.heartbeat');
            Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

            Route::get('/tenants', [TenantController::class, 'index'])->name('tenants.index');
            Route::get('/tenants/create', [TenantController::class, 'create'])->name('tenants.create');
            Route::post('/tenants', [TenantController::class, 'store'])->name('tenants.store');
            Route::get('/tenants/{tenant}', [TenantController::class, 'show'])->name('tenants.show');
            Route::put('/tenants/{tenant}/status', [TenantController::class, 'updateStatus'])->name('tenants.status');
        });
    });

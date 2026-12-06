<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\AuditLogController;
use App\Http\Controllers\Tenant\Auth\AcceptInvitationController;
use App\Http\Controllers\Tenant\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Tenant\Auth\NewPasswordController;
use App\Http\Controllers\Tenant\Auth\PasswordResetLinkController;
use App\Http\Controllers\Tenant\PatientController;
use App\Http\Controllers\Tenant\QueueDisplaySettingsController;
use App\Http\Controllers\Tenant\QueueEntryController;
use App\Http\Controllers\Tenant\RegistrationController;
use App\Http\Controllers\Tenant\SatusehatSettingsController;
use App\Http\Controllers\Tenant\UserController;
use App\Http\Controllers\Tenant\WaitingRoomDisplayController;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Middleware\EnsureTenantIsUsable;
use App\Http\Middleware\ScopeSessionToTenant;
use App\Models\User;
use App\Rules\TenantSlug;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;

/*
|--------------------------------------------------------------------------
| Rute Tenant — aplikasi klinik
|--------------------------------------------------------------------------
|
| Dilayani dari `{tenant}.<domain-pusat>`. Batasan domain di sini bukan
| kosmetik: karena rute tenant dan rute pusat dibedakan saat PENCOCOKAN rute,
| bukan di dalam controller, sebuah path yang lupa dipasangi middleware tetap
| tidak bisa bocor ke sisi yang salah.
|
| Seluruh autentikasi hidup di sini, bukan di rute pusat: tabel `users` ada
| di database tenant, jadi login hanya bermakna setelah tenant teridentifikasi.
|
| Modul klinis: pendaftaran (S2-04); antrian dan encounter menyusul.
|
*/

$centralDomain = config('tenancy.primary_central_domain');

// Subdomain yang dipesan untuk aplikasi pusat dikeluarkan lewat negative
// lookahead, supaya `admin.simklinik.id` tidak pernah dianggap tenant bernama
// "admin" dan jatuh ke rute pusat sebagaimana mestinya.
//
// Lookahead-nya diakhiri titik, bukan `$`. Pola parameter ini ditanam di
// tengah regex host, jadi `$` berarti akhir seluruh hostname — `(?!admin$)`
// akan selalu lolos untuk `admin.simklinik.id` dan penjagaannya tidak berbunyi.
$reserved = implode('|', array_map(
    'preg_quote',
    (array) config('tenancy.reserved_subdomains')
));

Route::domain('{tenant}.'.$centralDomain)
    // Pola slug diambil dari aturan validasinya, supaya tidak pernah ada slug
    // yang lolos validasi tapi tidak cocok dengan rute.
    ->where(['tenant' => "(?!(?:{$reserved})\\.)".TenantSlug::PATTERN])
    ->middleware([
        'web',
        InitializeTenancyBySubdomain::class,
        // Mengikat sesi ke tenant yang menerbitkannya. Cookie sesi sudah
        // terikat host, tapi ini menutup kasus cookie yang dipindah tangan.
        ScopeSessionToTenant::class,
        EnsureTenantIsUsable::class,
    ])
    ->group(function () {
        Route::middleware('guest')->group(function () {
            Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
            Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');

            Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
            Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
                ->middleware('throttle:tenant-password-email')
                ->name('password.email');

            Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
            Route::post('/reset-password', [NewPasswordController::class, 'store'])->name('password.store');

            Route::get('/invitation/{token}', [AcceptInvitationController::class, 'create'])->name('invitation.accept');
            Route::post('/invitation', [AcceptInvitationController::class, 'store'])->name('invitation.store');
        });

        // Display ruang tunggu (S2-09): TV tanpa login staf, lewat token yang
        // dibuat admin klinik. Di dalam grup tenant — klinik dikenali dari
        // subdomain dan status klinik tetap berlaku — tetapi di luar `auth`.
        // Token selalu 48 karakter alfanumerik; selain itu tidak menyentuh database.
        Route::get('/display/{token}', [WaitingRoomDisplayController::class, 'show'])
            ->where('token', '[A-Za-z0-9]{48}')
            ->middleware('throttle:queue-display')
            ->name('display.show');

        Route::middleware(['auth', EnforceIdleTimeout::class])->group(function () {
            Route::get('/', function () {
                // Identitas tenant sudah dibagikan ke setiap halaman lewat
                // HandleInertiaRequests::share(). Mengirimkannya lagi di sini akan
                // MENIMPA prop bersama itu — termasuk penanda `readOnly` yang
                // dipakai banner peringatan — dan bannernya diam-diam hilang.
                return Inertia::render('Tenant/Dashboard', [
                    // Dibaca dari database TENANT. Kalau angka ini pernah sama
                    // dengan angka tenant lain, isolasi database sedang bocor.
                    'jumlahPengguna' => User::count(),
                ]);
            })->name('tenant.dashboard');

            // Dipanggil frontend selama pengguna aktif mengetik tanpa berpindah
            // halaman, supaya form anamnesis yang panjang tidak berujung logout
            // saat disimpan. Middleware EnforceIdleTimeout yang memperbarui cap waktunya.
            Route::get('/session/heartbeat', fn () => response()->noContent())->name('session.heartbeat');

            Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

            // Middleware `permission:` di rute DAN Gate di controller. Rute
            // menolak lebih awal; policy tetap berlaku kalau controller yang
            // sama kelak dipanggil dari rute lain yang lupa dipasangi middleware.
            Route::get('/users', [UserController::class, 'index'])
                ->middleware('permission:user.view')
                ->name('users.index');
            Route::get('/users/create', [UserController::class, 'create'])
                ->middleware('permission:user.create')
                ->name('users.create');
            Route::post('/users', [UserController::class, 'store'])
                ->middleware('permission:user.create')
                ->name('users.store');

            Route::get('/audit-logs', [AuditLogController::class, 'index'])
                ->middleware('permission:audit_log.view')
                ->name('audit-logs.index');

            // Pendaftaran (S2-04). Pencarian NIK endpoint tersendiri, dibatasi
            // per petugas: ia memanggil SATUSEHAT atas nama klinik, dan tanpa
            // batas bisa dipakai menyisir NIK.
            Route::get('/registration', [RegistrationController::class, 'create'])
                ->middleware('permission:patient.create')
                ->name('registration.create');
            Route::post('/registration/lookup', [RegistrationController::class, 'lookup'])
                ->middleware(['permission:patient.create', 'throttle:patient-lookup'])
                ->name('registration.lookup');
            Route::post('/registration', [RegistrationController::class, 'store'])
                ->middleware('permission:patient.create')
                ->name('registration.store');

            // Ambil nomor antrian (S2-06) dan layar petugas antrian (S2-07).
            Route::post('/queue-entries', [QueueEntryController::class, 'store'])
                ->middleware('permission:queue.create')
                ->name('queue-entries.store');
            Route::get('/queue', [QueueEntryController::class, 'index'])
                ->middleware('permission:queue.view')
                ->name('queue.index');
            Route::post('/queue/{polyclinic}/call-next', [QueueEntryController::class, 'callNext'])
                ->middleware('permission:queue.update')
                ->whereNumber('polyclinic')
                ->name('queue.call-next');
            Route::post('/queue-entries/{queueEntry}/transition', [QueueEntryController::class, 'transition'])
                ->middleware('permission:queue.update')
                ->whereUuid('queueEntry')
                ->name('queue-entries.transition');
            Route::post('/queue-entries/{queueEntry}/recall', [QueueEntryController::class, 'recall'])
                ->middleware('permission:queue.update')
                ->whereUuid('queueEntry')
                ->name('queue-entries.recall');
            Route::patch('/queue-entries/{queueEntry}/priority', [QueueEntryController::class, 'updatePriority'])
                ->middleware('permission:queue.update')
                ->whereUuid('queueEntry')
                ->name('queue-entries.priority');

            // Pasien (S2-05). Detail dan form ubah membuka SATU rekam medis,
            // jadi akses bacanya dicatat (FR-M22.1); daftar tidak (keputusan #16).
            Route::get('/patients', [PatientController::class, 'index'])
                ->middleware('permission:patient.view')
                ->name('patients.index');
            Route::get('/patients/{patient}', [PatientController::class, 'show'])
                ->middleware(['permission:patient.view', 'audit.access:patient'])
                ->whereUuid('patient')
                ->name('patients.show');
            Route::get('/patients/{patient}/edit', [PatientController::class, 'edit'])
                ->middleware(['permission:patient.update', 'audit.access:patient'])
                ->whereUuid('patient')
                ->name('patients.edit');
            Route::put('/patients/{patient}', [PatientController::class, 'update'])
                ->middleware('permission:patient.update')
                ->whereUuid('patient')
                ->name('patients.update');
            // Cari ulang IHS satu pasien (S2-08): memanggil SATUSEHAT atas nama
            // klinik, jadi dibatasi seperti pencarian NIK di pendaftaran.
            Route::post('/patients/{patient}/ihs-lookup', [PatientController::class, 'retryIhs'])
                ->middleware(['permission:patient.update', 'throttle:patient-lookup'])
                ->whereUuid('patient')
                ->name('patients.ihs-lookup');

            Route::get('/settings/displays', [QueueDisplaySettingsController::class, 'index'])
                ->middleware('permission:clinic_setting.view')
                ->name('settings.displays');
            Route::post('/settings/displays', [QueueDisplaySettingsController::class, 'store'])
                ->middleware('permission:clinic_setting.update')
                ->name('settings.displays.store');
            Route::post('/settings/displays/{display}/revoke', [QueueDisplaySettingsController::class, 'revoke'])
                ->middleware('permission:clinic_setting.update')
                ->whereNumber('display')
                ->name('settings.displays.revoke');

            Route::get('/settings/satusehat', [SatusehatSettingsController::class, 'show'])
                ->middleware('permission:satusehat.view')
                ->name('settings.satusehat');
            Route::put('/settings/satusehat', [SatusehatSettingsController::class, 'update'])
                ->middleware('permission:satusehat.update')
                ->name('settings.satusehat.update');
            Route::post('/settings/satusehat/test', [SatusehatSettingsController::class, 'test'])
                ->middleware('permission:satusehat.update')
                ->name('settings.satusehat.test');
        });
    });

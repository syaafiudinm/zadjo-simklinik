<?php

declare(strict_types=1);

use App\Enums\TenantStatus;
use App\Enums\VendorActivity;
use App\Events\TenantProvisioningStepCompleted;
use App\Http\Requests\Vendor\VendorLoginRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VendorActivityLog;
use App\Models\VendorUser;
use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;

/*
|--------------------------------------------------------------------------
| S1-10 — Panel vendor minimal
|--------------------------------------------------------------------------
|
| Login vendor terpisah dari login klinik, daftar tenant, pembuatan tenant
| lewat job provisioning, dan perubahan status. Bukti bahwa panel ini tidak
| menembus isolasi klinik ada di TenantIsolationTest (butir 9).
|
*/

function activity(VendorActivity $event)
{
    return VendorActivityLog::where('event', $event->value)->get();
}

// ─── Login vendor ────────────────────────────────────────────────────────

it('mengarahkan tamu di panel vendor ke halaman login vendor', function () {
    $this->get($this->vendorUrl('/'))->assertRedirect($this->vendorUrl('/login'));
    $this->get($this->vendorUrl('/tenants'))->assertRedirect($this->vendorUrl('/login'));

    $this->get($this->vendorUrl('/login'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Vendor/Login'));
});

it('memasukkan operator vendor dan mencatatnya di jejak aktivitas pusat', function () {
    $vendor = $this->createVendor();

    loginVendorVia($this);

    expect($vendor->fresh()->last_login_at)->not->toBeNull()
        ->and(activity(VendorActivity::Login))->toHaveCount(1)
        ->and(activity(VendorActivity::Login)->first()->vendor_user_id)->toBe($vendor->id);

    $this->get($this->vendorUrl('/tenants'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Vendor/Tenants/Index')
            ->where('vendor.email', 'operator@simklinik.test')
            ->where('auth.user', null)
            ->where('tenant', null));
});

it('menolak password yang salah dengan pesan generik', function () {
    $this->createVendor();

    $this->from($this->vendorUrl('/login'))
        ->post($this->vendorUrl('/login'), ['email' => 'operator@simklinik.test', 'password' => 'salah-sekali-1'])
        ->assertSessionHasErrors(['email' => 'Email atau password tidak sesuai.']);

    $this->assertGuest('vendor');
    expect(activity(VendorActivity::LoginFailed)->first()->context)->toBe(['email' => 'operator@simklinik.test']);
});

it('tidak menerima akun staf klinik di panel vendor', function () {
    // Email dan password yang sama persis ada di database klinik. Panel vendor
    // tidak boleh pernah memeriksanya: tabel penggunanya terpisah.
    $tenant = $this->createTenant('klinik-melati');
    setPassword($tenant, 'admin@klinik-melati.test', PASSWORD_A);

    $this->from($this->vendorUrl('/login'))
        ->post($this->vendorUrl('/login'), ['email' => 'admin@klinik-melati.test', 'password' => PASSWORD_A])
        ->assertSessionHasErrors('email');

    $this->assertGuest('vendor');
    $this->assertGuest('web');
});

it('tidak menerima akun vendor di login klinik', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->createVendor();

    $this->from($this->tenantUrl($tenant, '/login'))
        ->post($this->tenantUrl($tenant, '/login'), ['email' => 'operator@simklinik.test', 'password' => PASSWORD_VENDOR])
        ->assertSessionHasErrors('email');

    $this->assertGuest('web');
    $this->assertGuest('vendor');
});

it('mengunci login vendor setelah percobaan gagal berulang', function () {
    $this->createVendor();

    foreach (range(1, VendorLoginRequest::MAX_ATTEMPTS) as $_) {
        $this->post($this->vendorUrl('/login'), ['email' => 'operator@simklinik.test', 'password' => 'salah-sekali-1']);
    }

    // Password benar pun ditolak selama terkunci.
    $this->post($this->vendorUrl('/login'), ['email' => 'operator@simklinik.test', 'password' => PASSWORD_VENDOR])
        ->assertSessionHasErrors('email');

    expect(session('errors')->first('email'))->toContain('Terlalu banyak percobaan');

    $this->assertGuest('vendor');
    expect(activity(VendorActivity::Lockout))->toHaveCount(1);
});

it('mengeluarkan operator vendor', function () {
    $this->createVendor();
    loginVendorVia($this);

    $this->post($this->vendorUrl('/logout'))->assertRedirect($this->vendorUrl('/login'));

    $this->assertGuest('vendor');
    expect(activity(VendorActivity::Logout)->first()->context)->toBe(['reason' => 'manual']);
});

it('mengeluarkan operator vendor yang idle melewati batas', function () {
    $this->createVendor();
    loginVendorVia($this);

    $this->travel(config('simklinik.vendor.idle_timeout_minutes') + 1)->minutes();

    $this->get($this->vendorUrl('/tenants'))
        ->assertRedirect($this->vendorUrl('/login'))
        ->assertSessionHas('status', fn (string $status) => str_contains($status, 'tidak ada aktivitas'));

    $this->assertGuest('vendor');
});

it('tidak melayani panel vendor di luar host admin', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->actingAs($this->createVendor(), 'vendor');

    $this->get($this->tenantUrl($tenant, '/tenants'))->assertNotFound();
    $this->get($this->centralUrl('/tenants'))->assertNotFound();
});

// ─── Daftar & detail tenant ──────────────────────────────────────────────

it('menampilkan semua klinik beserta statusnya', function () {
    $this->createTenant('klinik-melati');
    $this->createTenant('klinik-anggrek', ['status' => TenantStatus::ReadOnly]);
    $this->actingAs($this->createVendor(), 'vendor');

    $this->get($this->vendorUrl('/tenants'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Vendor/Tenants/Index')
            ->has('tenants', 2)
            ->where('tenants', fn ($tenants) => collect($tenants)->pluck('status', 'slug')->sortKeys()->all() === [
                'klinik-anggrek' => 'read_only',
                'klinik-melati' => 'active',
            ])
            ->where('tenants.0.url', fn (string $url) => str_ends_with($url, '.simklinik.test')));
});

it('menampilkan detail klinik tanpa kredensial databasenya', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->actingAs($this->createVendor(), 'vendor');

    $response = $this->get($this->vendorUrl('/tenants/klinik-melati'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Vendor/Tenants/Show')
            ->where('clinic.slug', 'klinik-melati')
            ->where('clinic.databaseName', $tenant->db_name)
            ->has('statusOptions', 3));

    expect($response->getContent())
        ->not->toContain($tenant->db_username)
        ->not->toContain($tenant->db_password);
});

// ─── Membuat tenant ──────────────────────────────────────────────────────

it('membuat klinik lewat job provisioning yang sama dengan tenant:create', function () {
    $this->actingAs($vendor = $this->createVendor(), 'vendor');

    $this->post($this->vendorUrl('/tenants'), [
        'name' => 'Klinik Melati',
        'slug' => 'klinik-melati',
        'admin_email' => 'Dr.Rina@Melati.test',
        'admin_name' => '',
        'plan' => '',
    ])->assertRedirect($this->vendorUrl('/tenants/klinik-melati'))
        ->assertSessionHasNoErrors();

    $tenant = Tenant::where('slug', 'klinik-melati')->firstOrFail();

    // Antrian test `sync`: job provisioning sudah selesai di request itu.
    expect($tenant->status)->toBe(TenantStatus::Active)
        ->and($tenant->plan)->toBe('pratama')
        ->and($tenant->run(fn () => User::where('email', 'dr.rina@melati.test')->first()?->hasRole('clinic_admin')))->toBeTrue();

    $registered = activity(VendorActivity::TenantRegistered)->sole();
    expect($registered->tenant_id)->toBe($tenant->id)
        ->and($registered->vendor_user_id)->toBe($vendor->id)
        ->and($registered->context)->toEqual(['admin_email' => 'dr.rina@melati.test', 'plan' => 'pratama']);
});

it('menolak slug yang dipesan, sudah dipakai, atau tidak valid tanpa membuat apa pun', function (string $slug) {
    $this->createTenant('klinik-melati');
    $this->actingAs($this->createVendor(), 'vendor');

    $this->post($this->vendorUrl('/tenants'), [
        'name' => 'Klinik Uji',
        'slug' => $slug,
        'admin_email' => 'admin@uji.test',
    ])->assertSessionHasErrors('slug');

    expect(Tenant::count())->toBe(1)
        ->and(activity(VendorActivity::TenantRegistered))->toBeEmpty();
})->with(['admin', 'horizon', 'klinik-melati', 'Klinik_Besar', '-klinik']);

it('melaporkan provisioning yang gagal dan tidak meninggalkan klinik setengah jadi', function () {
    Event::listen(TenantProvisioningStepCompleted::class, function (TenantProvisioningStepCompleted $event) {
        if ($event->step === 'migrate') {
            throw new RuntimeException('Kegagalan buatan');
        }
    });

    $this->actingAs($this->createVendor(), 'vendor');

    $this->from($this->vendorUrl('/tenants/create'))
        ->post($this->vendorUrl('/tenants'), [
            'name' => 'Klinik Gagal',
            'slug' => 'klinik-gagal',
            'admin_email' => 'admin@gagal.test',
        ])
        ->assertRedirect($this->vendorUrl('/tenants/create'))
        ->assertSessionHas('error', fn (string $error) => str_contains($error, 'Kegagalan buatan'));

    expect(Tenant::where('slug', 'klinik-gagal')->exists())->toBeFalse();
});

it('menampilkan kegagalan provisioning dari worker di daftar klinik', function () {
    // Di produksi provisioning berjalan di worker; request yang mendaftarkan
    // klinik sudah selesai saat kegagalannya terjadi. Simulasi: klinik
    // didaftarkan dari sesi ini, lalu worker membongkarnya dan menitipkan pesan.
    $this->actingAs($this->createVendor(), 'vendor');
    $tenant = app(TenantProvisioner::class)->register('klinik-gagal', 'Klinik Gagal', 'admin@gagal.test');
    session()->push('vendor.provisioning_watch', 'klinik-gagal');

    $this->get($this->vendorUrl('/tenants'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('tenants.0.status', 'provisioning')
            ->has('provisioningFailures', 0));

    cache()->put(TenantProvisioner::failureCacheKey('klinik-gagal'), ['step' => 'migrate', 'message' => 'Disk penuh'], 600);
    Tenant::withoutEvents(fn () => $tenant->delete());

    $this->get($this->vendorUrl('/tenants'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('tenants', 0)
            ->where('provisioningFailures.0.slug', 'klinik-gagal')
            ->where('provisioningFailures.0.step', TenantProvisioner::STEPS['migrate'])
            ->where('provisioningFailures.0.message', 'Disk penuh'));

    // Dilaporkan sekali saja.
    $this->get($this->vendorUrl('/tenants'))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('provisioningFailures', 0));
});

// ─── Status tenant ───────────────────────────────────────────────────────

it('mengubah status klinik dan langsung berlaku di subdomainnya', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->actingAs($vendor = $this->createVendor(), 'vendor');

    $this->put($this->vendorUrl('/tenants/klinik-melati/status'), [
        'status' => 'suspended',
        'reason' => 'Kontrak berakhir 30 November.',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($tenant->fresh()->status)->toBe(TenantStatus::Suspended);

    $change = activity(VendorActivity::TenantStatusChanged)->sole();
    expect($change->tenant_id)->toBe($tenant->id)
        ->and($change->vendor_user_id)->toBe($vendor->id)
        ->and($change->context)->toEqual(['from' => 'active', 'to' => 'suspended', 'reason' => 'Kontrak berakhir 30 November.']);

    // Request klinik berikutnya — tanpa restart, tanpa cache — melihat status baru.
    $this->freshProcess();
    $this->get($this->tenantUrl($tenant))
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Errors/TenantSuspended'));
});

it('memulihkan klinik hanya-baca menjadi aktif', function () {
    $tenant = $this->createTenant('klinik-anggrek', ['status' => TenantStatus::ReadOnly]);
    $this->actingAs($this->createVendor(), 'vendor');

    $this->put($this->vendorUrl('/tenants/klinik-anggrek/status'), [
        'status' => 'active',
        'reason' => 'Tagihan Oktober sudah lunas.',
    ])->assertSessionHasNoErrors();

    expect($tenant->fresh()->status)->toBe(TenantStatus::Active);
});

it('menolak perubahan status yang tidak sah', function (array $payload, string $field) {
    $tenant = $this->createTenant('klinik-melati');
    $this->actingAs($this->createVendor(), 'vendor');

    $this->put($this->vendorUrl('/tenants/klinik-melati/status'), $payload)->assertSessionHasErrors($field);

    expect($tenant->fresh()->status)->toBe(TenantStatus::Active)
        ->and(activity(VendorActivity::TenantStatusChanged))->toBeEmpty();
})->with([
    'ke provisioning' => [['status' => 'provisioning', 'reason' => 'Coba-coba saja ya.'], 'status'],
    'status sama' => [['status' => 'active', 'reason' => 'Tidak ada perubahan.'], 'status'],
    'tanpa alasan' => [['status' => 'read_only'], 'reason'],
    'alasan terlalu pendek' => [['status' => 'read_only', 'reason' => 'nunggak'], 'reason'],
]);

it('tidak mengizinkan status klinik yang masih disiapkan diubah', function () {
    $tenant = app(TenantProvisioner::class)->register('klinik-baru', 'Klinik Baru', 'admin@baru.test');
    $this->actingAs($this->createVendor(), 'vendor');

    $this->put($this->vendorUrl('/tenants/klinik-baru/status'), [
        'status' => 'active',
        'reason' => 'Ingin cepat dipakai.',
    ])->assertSessionHasErrors('status');

    expect($tenant->fresh()->status)->toBe(TenantStatus::Provisioning);

    Tenant::withoutEvents(fn () => $tenant->delete());
});

// ─── Akun operator ───────────────────────────────────────────────────────

it('membuat akun operator lewat artisan dan bisa dipakai login', function () {
    $this->artisan('vendor:user', ['email' => 'Ops@SIMKlinik.test', '--name' => 'Operator Satu'])
        ->expectsQuestion('Password (min. 10 karakter, huruf + angka)', PASSWORD_VENDOR)
        ->expectsQuestion('Ulangi password', PASSWORD_VENDOR)
        ->assertSuccessful();

    expect(VendorUser::where('email', 'ops@simklinik.test')->value('name'))->toBe('Operator Satu');

    loginVendorVia($this, 'ops@simklinik.test');
});

it('menolak password operator yang lemah', function () {
    $this->artisan('vendor:user', ['email' => 'ops@simklinik.test', '--name' => 'Operator Satu'])
        ->expectsQuestion('Password (min. 10 karakter, huruf + angka)', 'pendek')
        ->expectsQuestion('Ulangi password', 'pendek')
        ->assertFailed();

    expect(VendorUser::count())->toBe(0);
});

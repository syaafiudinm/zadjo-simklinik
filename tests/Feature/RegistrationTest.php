<?php

declare(strict_types=1);

use App\Enums\ConsentMethod;
use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\SatusehatPayloadArchive;
use App\Models\Tenant;
use App\Support\Patients\NikLookupReceipt;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Satusehat\FakeSatusehat;
use App\Support\Satusehat\SatusehatClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

/*
|--------------------------------------------------------------------------
| S2-04 — Form pendaftaran, lookup NIK, duplikat, consent
|--------------------------------------------------------------------------
|
| Semua tanpa jaringan kecuali satu test batas waktu, yang memakai server
| HTTP lokal sungguhan. Pasien uji "Ardianto Putra" adalah pasien uji resmi
| sandbox, ditiru FakeSatusehat dengan nama tersamar "Ar** Pu**".
|
*/

const ARDIANTO_NIK = '9271060312000001';

const ARDIANTO_IHS = 'P02478375538';

/** Struktur valid (Makassar, 15 Agustus 1990), tidak dikenal SATUSEHAT tiruan. */
const UNKNOWN_NIK = '7371011508900001';

beforeEach(function () {
    FakeSatusehat::register();
    $this->tenant = $this->createTenant('klinik-melati');
    $this->registrar = $this->createTenantUser($this->tenant, 'registrar');
});

afterEach(function () {
    FakeSatusehat::up();
});

function searchNik($test, string $nik, ?Tenant $tenant = null)
{
    $tenant ??= $test->tenant;

    return $test->actingAs($test->registrar)->postJson($test->tenantUrl($tenant, '/registration/lookup'), ['nik' => $nik]);
}

/** @param  array<string, mixed>  $overrides */
function registration(array $overrides = []): array
{
    return array_merge([
        'has_nik' => true,
        'nik' => ARDIANTO_NIK,
        'lookup_receipt' => null,
        'name' => 'Ardianto Putra',
        'birth_date' => '2000-12-03',
        'sex' => 'male',
        'mother_name' => 'Rahmawati',
        'address' => 'Jl. Pettarani No. 1, Makassar',
        'phone' => '0811-4000-000',
        'consent_method' => ConsentMethod::Initial->value,
        'consent_version' => config('simklinik.patient_consent.version'),
        'consent_given' => true,
    ], $overrides);
}

function submitRegistration($test, array $data, ?Tenant $tenant = null)
{
    $tenant ??= $test->tenant;

    return $test->actingAs($test->registrar)
        ->from($test->tenantUrl($tenant, '/registration'))
        ->post($test->tenantUrl($tenant, '/registration'), $data);
}

function errorFor(string $field): ?string
{
    return session('errors')?->first($field);
}

function solePatient(Tenant $tenant): Patient
{
    return $tenant->run(fn () => Patient::query()->sole());
}

function patientCount(Tenant $tenant): int
{
    return $tenant->run(fn () => Patient::count());
}

// ─── Pencarian NIK ───────────────────────────────────────────────────────

it('mencari NIK di SATUSEHAT tanpa menyimpan pasien dan tanpa mengirim nomor IHS ke browser', function () {
    $this->connectSatusehat($this->tenant);

    $response = searchNik($this, ARDIANTO_NIK)
        ->assertOk()
        ->assertJson([
            'status' => 'found',
            'maskedName' => 'Ar** Pu**',
            // Saran dari struktur NIK, bukan dari SATUSEHAT.
            'derived' => ['birthDate' => '2000-12-03', 'sex' => 'male'],
        ]);

    expect($response->getContent())->not->toContain(ARDIANTO_IHS)
        ->and($response->json('receipt'))->toBeString()->not->toBeEmpty();

    // Belum ada persetujuan: tidak ada pasien, tidak ada persetujuan. Yang
    // tercatat hanya arsip transport dengan NIK tersamar.
    $this->tenant->run(function () {
        expect(Patient::count())->toBe(0)
            ->and(PatientConsent::count())->toBe(0);
        $archive = SatusehatPayloadArchive::query()->sole();
        expect($archive->url)->not->toContain(ARDIANTO_NIK)
            ->and($archive->response_body)->toBeNull();
    });
});

it('menemukan pasien lama di klinik sendiri tanpa bertanya ke SATUSEHAT', function () {
    $this->connectSatusehat($this->tenant);
    $existing = $this->tenant->run(fn () => Patient::factory()->create(['nik' => UNKNOWN_NIK, 'name' => 'Siti Aminah']));

    searchNik($this, '7371 0115 0890 0001')
        ->assertOk()
        ->assertJson([
            'status' => 'existing',
            'patient' => ['id' => $existing->id, 'medicalRecordNumber' => $existing->medical_record_number, 'name' => 'Siti Aminah'],
        ]);

    expect(Http::recorded())->toBeEmpty();
});

it('menolak NIK yang strukturnya tidak valid sebelum bertanya ke SATUSEHAT', function () {
    $this->connectSatusehat($this->tenant);

    searchNik($this, '9934567890123456')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['nik' => 'Kode provinsi']);

    expect(Http::recorded())->toBeEmpty();
});

it('membatasi jumlah pencarian NIK per petugas', function () {
    foreach (range(1, 30) as $i) {
        searchNik($this, '123')->assertUnprocessable();
    }

    searchNik($this, '123')->assertTooManyRequests();

    // Petugas lain di klinik yang sama tidak ikut terkunci.
    $this->registrar = $this->createTenantUser($this->tenant, 'registrar');
    searchNik($this, '123')->assertUnprocessable();
});

// ─── Menyimpan pasien ────────────────────────────────────────────────────

it('memasang nomor IHS dan mencatat persetujuan bila nama cocok dengan nama tersamar', function () {
    $this->connectSatusehat($this->tenant);
    $receipt = searchNik($this, ARDIANTO_NIK)->json('receipt');

    $response = submitRegistration($this, registration(['lookup_receipt' => $receipt]))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('justRegistered', true);

    $patient = solePatient($this->tenant);
    $response->assertRedirect($this->tenantUrl($this->tenant, '/registration?patient='.$patient->id));
    expect($patient->identity_status)->toBe(IdentityStatus::Verified)
        ->and($patient->ihs_number)->toBe(ARDIANTO_IHS)
        ->and($patient->ihs_pending_reason)->toBeNull()
        ->and($patient->ihs_checked_at)->not->toBeNull()
        ->and($patient->ihs_attempts)->toBe(1)
        ->and($patient->medical_record_number)->toEndWith('-00001');

    $consent = $this->tenant->run(fn () => PatientConsent::query()->sole());
    expect($consent->patient_id)->toBe($patient->id)
        ->and($consent->text_version)->toBe(config('simklinik.patient_consent.version'))
        ->and($consent->method)->toBe(ConsentMethod::Initial)
        ->and($consent->recorded_by)->toBe($this->registrar->id);
});

it('tidak memasang nomor IHS bila nama yang diketik tidak cocok dengan nama tersamar', function () {
    $this->connectSatusehat($this->tenant);
    $receipt = searchNik($this, ARDIANTO_NIK)->json('receipt');

    submitRegistration($this, registration(['lookup_receipt' => $receipt, 'name' => 'Budi Santoso']))->assertSessionHasNoErrors();

    $patient = solePatient($this->tenant);
    expect($patient->identity_status)->toBe(IdentityStatus::IhsPending)
        ->and($patient->ihs_number)->toBeNull()
        ->and($patient->ihs_pending_reason)->toBe(IhsPendingReason::NameMismatch);
});

it('tidak memasang nomor IHS yang sudah dipakai pasien lain di klinik ini', function () {
    $this->connectSatusehat($this->tenant);
    $this->tenant->run(fn () => Patient::factory()->verified(ARDIANTO_IHS)->create());
    $receipt = searchNik($this, ARDIANTO_NIK)->json('receipt');

    submitRegistration($this, registration(['lookup_receipt' => $receipt]))->assertSessionHasNoErrors();

    $patient = $this->tenant->run(fn () => Patient::query()->where('nik', ARDIANTO_NIK)->sole());
    expect($patient->identity_status)->toBe(IdentityStatus::IhsPending)
        ->and($patient->ihs_pending_reason)->toBe(IhsPendingReason::IhsInUse);
});

it('mengabaikan nomor IHS yang dikirim langsung dari browser', function () {
    submitRegistration($this, registration(['ihs_number' => ARDIANTO_IHS, 'identity_status' => 'verified']))->assertSessionHasNoErrors();

    $patient = solePatient($this->tenant);
    expect($patient->identity_status)->toBe(IdentityStatus::IhsPending)
        ->and($patient->ihs_number)->toBeNull()
        ->and($patient->ihs_pending_reason)->toBe(IhsPendingReason::NotChecked)
        ->and($patient->ihs_attempts)->toBe(0);
});

it('menyimpan pasien sebagai IHS tertunda bila SATUSEHAT tidak menemukannya', function () {
    $this->connectSatusehat($this->tenant);
    $receipt = searchNik($this, UNKNOWN_NIK)->assertJson(['status' => 'not_found'])->json('receipt');

    submitRegistration($this, registration(['nik' => UNKNOWN_NIK, 'lookup_receipt' => $receipt, 'birth_date' => '1990-08-15']))
        ->assertSessionHasNoErrors();

    expect(solePatient($this->tenant)->ihs_pending_reason)->toBe(IhsPendingReason::NotFound);
});

it('tetap mendaftarkan pasien saat SATUSEHAT mati', function () {
    $this->connectSatusehat($this->tenant);
    FakeSatusehat::down();

    $lookup = searchNik($this, ARDIANTO_NIK)->assertOk()->assertJson(['status' => 'unavailable']);
    expect($lookup->json('message'))->toContain('tidak dapat dihubungi');

    submitRegistration($this, registration(['lookup_receipt' => $lookup->json('receipt')]))->assertSessionHasNoErrors();

    $patient = solePatient($this->tenant);
    expect($patient->identity_status)->toBe(IdentityStatus::IhsPending)
        ->and($patient->ihs_pending_reason)->toBe(IhsPendingReason::Unreachable);
});

it('menjawab pencarian dalam batas waktu dan tetap menyimpan pasien saat SATUSEHAT lambat', function () {
    withSlowSatusehat(function () {
        $this->connectSatusehat($this->tenant);

        $started = microtime(true);
        $lookup = searchNik($this, ARDIANTO_NIK)->assertOk()->assertJson(['status' => 'unavailable']);
        expect(microtime(true) - $started)->toBeLessThan(5.0);

        // Simpan tidak memanggil SATUSEHAT sama sekali — server lambat yang
        // sama masih hidup di sini, dan simpan tetap seketika.
        $started = microtime(true);
        submitRegistration($this, registration(['lookup_receipt' => $lookup->json('receipt')]))->assertSessionHasNoErrors();
        expect(microtime(true) - $started)->toBeLessThan(2.0);
    });

    $patient = solePatient($this->tenant);
    expect($patient->identity_status)->toBe(IdentityStatus::IhsPending)
        ->and($patient->ihs_pending_reason)->toBe(IhsPendingReason::Unreachable);
});

it('tetap mendaftarkan pasien saat kredensial SATUSEHAT klinik belum diisi', function () {
    $lookup = searchNik($this, ARDIANTO_NIK)->assertOk()->assertJson(['status' => 'unavailable']);
    expect($lookup->json('message'))->toContain('belum diisi');

    submitRegistration($this, registration(['lookup_receipt' => $lookup->json('receipt')]))->assertSessionHasNoErrors();

    expect(solePatient($this->tenant)->ihs_pending_reason)->toBe(IhsPendingReason::IntegrationError);
});

it('tidak memilih nomor IHS saat NIK ambigu, dan tidak memperlihatkan nomor-nomor itu ke petugas', function () {
    $this->connectSatusehat($this->tenant);
    config([
        'satusehat.environments.staging.oauth_url' => 'https://ambigu.satusehat.test/oauth2/v1',
        'satusehat.environments.staging.fhir_url' => 'https://ambigu.satusehat.test/fhir-r4/v1',
    ]);
    $record = fn (string $ihs) => ['resource' => [
        'resourceType' => 'Patient', 'id' => $ihs, 'active' => true,
        'identifier' => [['system' => SatusehatClient::IHS_SYSTEM, 'value' => $ihs]],
        'name' => [['text' => 'Ar** Pu**']],
    ]];
    Http::fake([
        'ambigu.satusehat.test/oauth2/*' => Http::response(['access_token' => 'fake-ambigu', 'expires_in' => '14399']),
        'ambigu.satusehat.test/fhir-r4/v1/Patient*' => Http::response(['resourceType' => 'Bundle', 'total' => 2, 'entry' => [$record('P11111111111'), $record('P22222222222')]]),
    ]);

    $lookup = searchNik($this, ARDIANTO_NIK)->assertOk()->assertJson(['status' => 'ambiguous']);
    expect($lookup->getContent())->not->toContain('P11111111111')->not->toContain('P22222222222');

    submitRegistration($this, registration(['lookup_receipt' => $lookup->json('receipt')]))->assertSessionHasNoErrors();

    $patient = solePatient($this->tenant);
    expect($patient->ihs_number)->toBeNull()
        ->and($patient->ihs_pending_reason)->toBe(IhsPendingReason::Ambiguous)
        ->and($patient->ihs_pending_reason->needsReview())->toBeTrue();
});

// ─── Kuitansi pencarian ──────────────────────────────────────────────────

it('menolak hasil pencarian untuk NIK lain, yang kedaluwarsa, atau yang dirusak', function (Closure $tamper) {
    $this->connectSatusehat($this->tenant);
    $receipt = searchNik($this, ARDIANTO_NIK)->json('receipt');

    $data = $tamper($receipt, $this->tenant);

    submitRegistration($this, registration($data))->assertSessionHasErrors('nik');
    expect(errorFor('nik'))->toContain('Tekan "Cari" sekali lagi');

    expect(patientCount($this->tenant))->toBe(0);
})->with([
    // NIK diganti setelah dicari: IHS orang pertama tidak boleh ikut ke orang kedua.
    'NIK lain' => [fn (string $r) => ['lookup_receipt' => $r, 'nik' => UNKNOWN_NIK, 'birth_date' => '1990-08-15']],
    // Dibuat langsung, bukan dengan memajukan jam: sesi petugas sendiri
    // sudah habis karena idle sebelum kuitansinya kedaluwarsa.
    'kedaluwarsa' => [fn (string $r, Tenant $t) => ['lookup_receipt' => (new NikLookupReceipt(
        $t->getTenantKey(), ARDIANTO_NIK, ARDIANTO_IHS, 'Ar** Pu**', null,
        CarbonImmutable::now()->subMinutes(NikLookupReceipt::TTL_MINUTES + 1),
    ))->seal()]],
    'dirusak' => [fn (string $r) => ['lookup_receipt' => substr($r, 0, -8).'AAAAAAAA']],
]);

// ─── Duplikat ────────────────────────────────────────────────────────────

it('menolak NIK yang sudah terdaftar dengan menyebut nomor rekam medisnya', function () {
    $existing = $this->tenant->run(fn () => Patient::factory()->create(['nik' => ARDIANTO_NIK]));

    submitRegistration($this, registration())->assertSessionHasErrors('nik');
    expect(errorFor('nik'))->toContain($existing->medical_record_number);

    expect(patientCount($this->tenant))->toBe(1);
});

it('memperingatkan pasien mirip dan menyimpannya hanya setelah dikonfirmasi', function () {
    $this->tenant->run(fn () => Patient::factory()->temporary()->create([
        'name' => 'Ny. Siti Aminah', 'birth_date' => '1990-08-15', 'mother_name' => 'Hasnah',
    ]));
    $data = registration(['nik' => UNKNOWN_NIK, 'name' => 'Siti Aminah', 'birth_date' => '1990-08-15', 'mother_name' => 'Hasnah']);

    submitRegistration($this, $data)
        ->assertSessionHasErrors('confirm_duplicate')
        ->assertSessionHas('possibleDuplicates', fn (array $list) => count($list) === 1 && $list[0]['name'] === 'Ny. Siti Aminah');
    expect(patientCount($this->tenant))->toBe(1);

    submitRegistration($this, [...$data, 'confirm_duplicate' => true])->assertSessionHasNoErrors();
    expect(patientCount($this->tenant))->toBe(2);
});

it('tidak menganggap mirip pasien dengan nama ibu atau tanggal lahir berbeda', function (array $other) {
    $this->tenant->run(fn () => Patient::factory()->create(array_merge(
        ['name' => 'Siti Aminah', 'birth_date' => '1990-08-15', 'mother_name' => 'Hasnah'],
        $other,
    )));

    submitRegistration($this, registration(['nik' => UNKNOWN_NIK, 'name' => 'Siti Aminah', 'birth_date' => '1990-08-15', 'mother_name' => 'Hasnah']))
        ->assertSessionHasNoErrors();

    expect(patientCount($this->tenant))->toBe(2);
})->with([
    'nama ibu berbeda' => [['mother_name' => 'Fatimah']],
    'tanggal lahir berbeda' => [['birth_date' => '1991-08-15']],
    'nama berbeda' => [['name' => 'Siti Rahmah Nurdin']],
]);

// ─── Tanpa NIK & persetujuan ─────────────────────────────────────────────

it('menyimpan pasien tanpa NIK sebagai identitas sementara dengan alasan wajib', function () {
    $data = registration(['has_nik' => false, 'nik' => null, 'name' => 'Bayi Ny. Rahmawati', 'birth_date' => now()->toDateString()]);

    submitRegistration($this, $data)->assertSessionHasErrors('temporary_reason');
    expect(patientCount($this->tenant))->toBe(0);

    submitRegistration($this, [...$data, 'temporary_reason' => 'Bayi baru lahir, belum punya NIK'])->assertSessionHasNoErrors();

    $patient = solePatient($this->tenant);
    expect($patient->identity_status)->toBe(IdentityStatus::Temporary)
        ->and($patient->nik)->toBeNull()
        ->and($patient->temporary_reason)->toBe('Bayi baru lahir, belum punya NIK');
});

it('tidak menyimpan apa pun tanpa persetujuan pasien atas teks yang berlaku', function (array $overrides, string $field) {
    submitRegistration($this, registration($overrides))->assertSessionHasErrors($field);

    $this->tenant->run(fn () => expect(Patient::count() + PatientConsent::count())->toBe(0));
})->with([
    'belum disetujui' => [['consent_given' => false], 'consent_given'],
    'tanpa cara persetujuan' => [['consent_method' => ''], 'consent_method'],
    // Teks klinik berubah saat form terbuka: persetujuan atas teks lama ditolak.
    'versi teks lama' => [['consent_version' => 'versi-lama'], 'consent_version'],
]);

it('memakai teks persetujuan milik klinik bila ada', function () {
    $this->tenant->settings()->create(['key' => 'patient.consent', 'value' => ['version' => 'melati-v2', 'text' => 'Persetujuan {klinik}.']]);

    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, '/registration'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Registration/Create')
            ->where('consent.version', 'melati-v2')
            ->where('consent.text', 'Persetujuan Klinik klinik-melati.'));

    submitRegistration($this, registration())->assertSessionHasErrors('consent_version');
    submitRegistration($this, registration(['consent_version' => 'melati-v2']))->assertSessionHasNoErrors();

    expect($this->tenant->run(fn () => PatientConsent::query()->sole()->text_version))->toBe('melati-v2');
});

// ─── Hak akses ───────────────────────────────────────────────────────────

it('hanya membuka pendaftaran untuk peran yang berhak mendaftarkan pasien', function (string $role) {
    $user = $this->createTenantUser($this->tenant, $role);

    $this->actingAs($user)->get($this->tenantUrl($this->tenant, '/registration'))->assertForbidden();
    $this->actingAs($user)->postJson($this->tenantUrl($this->tenant, '/registration/lookup'), ['nik' => ARDIANTO_NIK])->assertForbidden();
    $this->actingAs($user)->post($this->tenantUrl($this->tenant, '/registration'), registration())->assertForbidden();

    expect(patientCount($this->tenant))->toBe(0)
        ->and(Http::recorded())->toBeEmpty();
})->with(['nurse', 'clinic_admin', 'cashier']);

it('menampilkan menu dan halaman pendaftaran untuk petugas pendaftaran', function () {
    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, '/registration'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Registration/Create')
            ->where('satusehat.configured', false)
            ->where('consent.version', config('simklinik.patient_consent.version'))
            ->has('consentMethods', 3)
            ->where('registered', null));
});

it('membuka pendaftaran sampai simpan untuk setiap peran bawaan yang boleh mendaftarkan pasien', function () {
    // Peran yang bisa membuka halaman tapi ditolak saat Simpan adalah jebakan
    // bagi petugas: patient.create tanpa consent.create.
    foreach (PermissionCatalog::roles() as $role) {
        $permissions = PermissionCatalog::permissionsForRole($role);

        if (in_array('patient.create', $permissions, true)) {
            expect(in_array('consent.create', $permissions, true))->toBeTrue("Peran {$role} bisa mendaftarkan pasien tanpa bisa mencatat persetujuan.");
        }
    }

    $this->registrar = $this->createTenantUser($this->tenant, 'medical_record_officer');
    submitRegistration($this, registration())->assertSessionHasNoErrors();
    expect(patientCount($this->tenant))->toBe(1);
});

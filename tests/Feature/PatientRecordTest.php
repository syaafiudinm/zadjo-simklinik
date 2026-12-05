<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\ConsentMethod;
use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Tenant;
use Inertia\Testing\AssertableInertia;

/*
|--------------------------------------------------------------------------
| S2-05 — Pencarian & detail pasien, audit akses baca, amandemen identitas
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    $this->tenant = $this->createTenant('klinik-melati');
    $this->registrar = $this->createTenantUser($this->tenant, 'registrar');
});

function makePatient(Tenant $tenant, array $attributes = [], ?string $state = null): Patient
{
    return $tenant->run(function () use ($attributes, $state) {
        $factory = Patient::factory();
        $factory = match ($state) {
            'verified' => $factory->verified(),
            'temporary' => $factory->temporary(),
            default => $factory,
        };

        return $factory->create($attributes);
    });
}

function patientAudits(Tenant $tenant, AuditEvent $event)
{
    return $tenant->run(fn () => AuditLog::query()->where('event', $event)->where('auditable_type', (new Patient)->getMorphClass())->orderBy('id')->get());
}

/** @return list<string> Nomor RM pada halaman daftar untuk query ini. */
function searchPatients($test, array $query): array
{
    $numbers = [];

    $test->actingAs($test->registrar)
        ->get($test->tenantUrl($test->tenant, '/patients?'.http_build_query($query)))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$numbers) {
            $page->component('Patients/Index');
            $numbers = array_column($page->toArray()['props']['patients']['data'], 'medicalRecordNumber');
        });

    return $numbers;
}

/** @param  array<string, mixed>  $overrides */
function amendment(Patient $patient, array $overrides = []): array
{
    // Cast tanggal butuh koneksi tenant, jadi dibaca di dalam konteks klinik.
    return test()->tenant->run(fn () => array_merge([
        'nik' => $patient->nik,
        'name' => $patient->name,
        'birth_date' => $patient->birth_date->toDateString(),
        'sex' => $patient->sex->value,
        'mother_name' => $patient->mother_name,
        'address' => $patient->address,
        'phone' => $patient->phone,
        'reason' => 'Salah ketik saat pendaftaran, dikoreksi sesuai KTP.',
    ], $overrides));
}

function amend($test, Patient $patient, array $data)
{
    return $test->actingAs($test->registrar)
        ->from($test->tenantUrl($test->tenant, "/patients/{$patient->id}/edit"))
        ->put($test->tenantUrl($test->tenant, "/patients/{$patient->id}"), $data);
}

// ─── Pencarian ───────────────────────────────────────────────────────────

it('mencari pasien dengan NIK, nomor RM, awalan kata nama, tanggal lahir, dan status', function () {
    $siti = makePatient($this->tenant, ['name' => 'Siti Aminah', 'nik' => '7371015508900001', 'birth_date' => '1990-08-15']);
    $budi = makePatient($this->tenant, ['name' => 'Budi Santoso', 'nik' => '7371010101850002', 'birth_date' => '1985-01-01'], 'verified');
    $bayi = makePatient($this->tenant, ['name' => 'Bayi Ny. Aminah', 'birth_date' => '2026-01-01'], 'temporary');

    expect(searchPatients($this, ['q' => '7371015508900001']))->toBe([$siti->medical_record_number])
        ->and(searchPatients($this, ['q' => '7371 0101 0185']))->toBe([$budi->medical_record_number])
        ->and(searchPatients($this, ['q' => substr($budi->medical_record_number, -5)]))->toBe([$budi->medical_record_number])
        ->and(searchPatients($this, ['q' => $bayi->medical_record_number]))->toBe([$bayi->medical_record_number])
        // Awalan kata mana pun, tidak peka huruf besar, diurutkan menurut nama.
        ->and(searchPatients($this, ['q' => 'amin']))->toBe([$bayi->medical_record_number, $siti->medical_record_number])
        ->and(searchPatients($this, ['q' => 'siti AMI']))->toBe([$siti->medical_record_number])
        // Di tengah kata tidak cocok: "min" bukan awal kata mana pun.
        ->and(searchPatients($this, ['q' => 'min']))->toBe([])
        ->and(searchPatients($this, ['birth_date' => '1985-01-01']))->toBe([$budi->medical_record_number])
        ->and(searchPatients($this, ['q' => 'amin', 'status' => 'temporary']))->toBe([$bayi->medical_record_number])
        // Tanpa pencarian: yang terbaru dulu.
        ->and(searchPatients($this, []))->toBe([$bayi->medical_record_number, $budi->medical_record_number, $siti->medical_record_number]);
});

it('memperlakukan karakter wildcard di kotak pencarian sebagai teks biasa', function () {
    makePatient($this->tenant, ['name' => 'Siti Aminah']);

    expect(searchPatients($this, ['q' => '%']))->toBe([])
        ->and(searchPatients($this, ['q' => '_iti']))->toBe([]);
});

it('menampilkan NIK tersamar di daftar dan tidak mencatat baris daftar sebagai akses rekam medis', function () {
    makePatient($this->tenant, ['nik' => '7371015508900001']);

    $response = $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, '/patients'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('patients.data.0.nikMasked', '************0001'));

    expect($response->getContent())->not->toContain('7371015508900001')
        ->and(patientAudits($this->tenant, AuditEvent::Viewed))->toHaveCount(0);
});

// ─── Detail & audit akses baca ───────────────────────────────────────────

it('mencatat satu baris audit saat detail pasien dibuka, dan tidak lagi dalam jendela 60 detik', function () {
    $patient = makePatient($this->tenant);

    foreach (range(1, 3) as $_) {
        $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Patients/Show')
                ->where('patient.nik', $patient->nik)
                ->where('patient.medicalRecordNumber', $patient->medical_record_number));
    }

    $viewed = patientAudits($this->tenant, AuditEvent::Viewed);
    expect($viewed)->toHaveCount(1)
        ->and($viewed->first()->actor_id)->toBe($this->registrar->id)
        ->and($viewed->first()->auditable_id)->toBe($patient->id)
        ->and($viewed->first()->auditable_label)->toBe('Pasien '.$patient->medical_record_number);

    $this->travel(config('simklinik.audit.access_dedup_seconds') + 1)->seconds();
    $this->freshProcess();
    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))->assertOk();

    expect(patientAudits($this->tenant, AuditEvent::Viewed))->toHaveCount(2);
});

it('mencatat pembukaan form ubah sebagai akses rekam medis', function () {
    $patient = makePatient($this->tenant);

    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}/edit"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Patients/Edit'));

    expect(patientAudits($this->tenant, AuditEvent::Viewed))->toHaveCount(1);
});

it('menjawab 404 untuk pasien yang tidak ada atau id yang bukan UUID', function (string $id) {
    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, "/patients/{$id}"))->assertNotFound();

    expect(patientAudits($this->tenant, AuditEvent::Viewed))->toHaveCount(0);
})->with(['01936f3e-0000-7000-8000-000000000000', 'bukan-uuid', '1']);

it('menampilkan persetujuan hanya kepada yang berhak melihatnya', function () {
    $patient = makePatient($this->tenant);
    $this->tenant->run(fn () => $patient->consents()->create([
        'text_version' => 'bawaan-2026-12', 'method' => ConsentMethod::Initial, 'recorded_by' => $this->registrar->id, 'recorded_at' => now(),
    ]));

    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('consents', 1)
            ->where('consents.0.textVersion', 'bawaan-2026-12')
            ->where('consents.0.recordedBy', $this->registrar->name));

    $this->freshProcess();
    $this->actingAs($this->createTenantUser($this->tenant, 'nurse'))->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('consents', null));
});

// ─── Amandemen identitas ─────────────────────────────────────────────────

it('mengamandemen identitas dengan alasan dan mencatat nilai sebelum-sesudah di jejak audit', function () {
    $patient = makePatient($this->tenant, ['name' => 'Siti Aminh']);

    amend($this, $patient, amendment($patient, ['name' => 'Siti Aminah']))
        ->assertSessionHasNoErrors()
        ->assertRedirect($this->tenantUrl($this->tenant, "/patients/{$patient->id}"));

    expect($this->tenant->run(fn () => $patient->fresh()->name))->toBe('Siti Aminah');

    $amended = patientAudits($this->tenant, AuditEvent::Amended)->sole();
    expect($amended->reason)->toBe('Salah ketik saat pendaftaran, dikoreksi sesuai KTP.')
        ->and($amended->old_values)->toBe(['name' => 'Siti Aminh'])
        ->and($amended->new_values)->toBe(['name' => 'Siti Aminah'])
        ->and($amended->actor_id)->toBe($this->registrar->id);

    // Riwayat amandemen tampil di detail pasien.
    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('amendments', 1)
            ->where('amendments.0.changes.0', ['field' => 'name', 'old' => 'Siti Aminh', 'new' => 'Siti Aminah']));
});

it('menolak amandemen tanpa alasan yang cukup dan tidak mengubah apa pun', function (string $reason) {
    $patient = makePatient($this->tenant, ['name' => 'Siti Aminh']);

    amend($this, $patient, amendment($patient, ['name' => 'Siti Aminah', 'reason' => $reason]))->assertSessionHasErrors('reason');

    expect($this->tenant->run(fn () => $patient->fresh()->name))->toBe('Siti Aminh')
        ->and(patientAudits($this->tenant, AuditEvent::Amended))->toHaveCount(0)
        ->and(patientAudits($this->tenant, AuditEvent::Updated))->toHaveCount(0);
})->with(['', 'typo', '         ']);

it('tidak mencatat apa pun bila tidak ada yang berubah', function () {
    $patient = makePatient($this->tenant);

    amend($this, $patient, amendment($patient))->assertSessionHas('status', 'Tidak ada perubahan.');

    expect(patientAudits($this->tenant, AuditEvent::Amended))->toHaveCount(0);
});

it('melengkapi identitas sementara dengan NIK menjadi IHS tertunda untuk dicari ulang', function () {
    $patient = makePatient($this->tenant, ['name' => 'Bayi Ny. Rahmawati', 'birth_date' => '2026-01-10', 'sex' => 'female'], 'temporary');

    amend($this, $patient, amendment($patient, ['nik' => '7371015001260001', 'name' => 'Aisyah Putri', 'reason' => 'NIK bayi sudah terbit dari Dukcapil.']))
        ->assertSessionHasNoErrors();

    $patient = $this->tenant->run(fn () => $patient->fresh());
    expect($patient->nik)->toBe('7371015001260001')
        ->and($patient->identity_status)->toBe(IdentityStatus::IhsPending)
        ->and($patient->ihs_pending_reason)->toBe(IhsPendingReason::NotChecked)
        ->and($patient->temporary_reason)->toBeNull();

    $amended = patientAudits($this->tenant, AuditEvent::Amended)->sole();
    expect($amended->old_values['identity_status'])->toBe('temporary')
        ->and($amended->new_values['identity_status'])->toBe('ihs_pending');
});

it('melepas nomor IHS lama saat NIK pasien terverifikasi dikoreksi', function () {
    $patient = makePatient($this->tenant, ['nik' => '7371015508900001'], 'verified');

    amend($this, $patient, amendment($patient, ['nik' => '7371015508900002']))->assertSessionHasNoErrors();

    $patient = $this->tenant->run(fn () => $patient->fresh());
    expect($patient->identity_status)->toBe(IdentityStatus::IhsPending)
        ->and($patient->ihs_number)->toBeNull()
        ->and($patient->ihs_attempts)->toBe(0)
        ->and($patient->ihs_checked_at)->toBeNull()
        ->and($patient->ihs_pending_reason)->toBe(IhsPendingReason::NotChecked);
});

it('mempertahankan nomor IHS saat hanya nama atau alamat yang dikoreksi', function () {
    $patient = makePatient($this->tenant, [], 'verified');

    amend($this, $patient, amendment($patient, ['address' => 'Jl. Baru No. 2']))->assertSessionHasNoErrors();

    $fresh = $this->tenant->run(fn () => $patient->fresh());
    expect($fresh->identity_status)->toBe(IdentityStatus::Verified)
        ->and($fresh->ihs_number)->toBe($patient->ihs_number);
});

it('menolak NIK milik pasien lain, NIK tidak valid, dan pengosongan NIK', function (Closure $nik, string $message) {
    $other = makePatient($this->tenant, ['nik' => '7371015508900009']);
    $patient = makePatient($this->tenant, ['nik' => '7371015508900001']);

    amend($this, $patient, amendment($patient, ['nik' => $nik($other)]))->assertSessionHasErrors('nik');

    expect(session('errors')->first('nik'))->toContain($message === 'RM' ? $other->medical_record_number : $message)
        ->and($this->tenant->run(fn () => $patient->fresh()->nik))->toBe('7371015508900001');
})->with([
    'milik pasien lain' => [fn (Patient $other) => $other->nik, 'RM'],
    'struktur tidak valid' => [fn () => '9934567890123456', 'Kode provinsi'],
    'dikosongkan' => [fn () => '', 'tidak bisa dikosongkan'],
]);

// ─── Hak akses ───────────────────────────────────────────────────────────

it('hanya menampilkan menu sesuai hak petugas pendaftaran, dan menolak akses langsung ke yang lain', function () {
    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, '/patients'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.permissions', fn ($permissions) => collect($permissions)->contains('patient.view')
                && collect($permissions)->contains('patient.create')
                && ! collect($permissions)->contains('user.view')
                && ! collect($permissions)->contains('audit_log.view')
                && ! collect($permissions)->contains('satusehat.view')));

    foreach (['/users', '/audit-logs', '/settings/satusehat'] as $path) {
        $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, $path))->assertForbidden();
    }
});

it('menolak daftar dan detail pasien bagi peran tanpa patient.view, tanpa mencatatnya sebagai akses', function () {
    $patient = makePatient($this->tenant);
    $admin = $this->adminOf($this->tenant);

    $this->actingAs($admin)->get($this->tenantUrl($this->tenant, '/patients'))->assertForbidden();
    $this->actingAs($admin)->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))->assertForbidden();

    expect(patientAudits($this->tenant, AuditEvent::Viewed))->toHaveCount(0);
});

it('mengizinkan perawat melihat pasien tetapi tidak mengubah identitasnya', function () {
    $patient = makePatient($this->tenant, ['name' => 'Siti Aminah']);
    $this->registrar = $this->createTenantUser($this->tenant, 'nurse');

    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}"))->assertOk();
    $this->actingAs($this->registrar)->get($this->tenantUrl($this->tenant, "/patients/{$patient->id}/edit"))->assertForbidden();
    amend($this, $patient, amendment($patient, ['name' => 'Nama Lain Sekali']))->assertForbidden();

    expect($this->tenant->run(fn () => $patient->fresh()->name))->toBe('Siti Aminah');
});

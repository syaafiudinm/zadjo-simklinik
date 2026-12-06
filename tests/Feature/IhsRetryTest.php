<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Enums\TenantStatus;
use App\Jobs\RetryPendingIhs;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Tenant;
use App\Support\Patients\IhsRetrier;
use App\Support\Patients\IhsRetrySchedule;
use App\Support\Satusehat\FakeSatusehat;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

/*
|--------------------------------------------------------------------------
| S2-08 — Pencarian ulang IHS terjadwal
|--------------------------------------------------------------------------
*/

const ARDIANTO = '9271060312000001'; // "Ardianto Putra", P02478375538
const CLAUDIA = '9204014804000002';  // "Claudia Sintia", P03647103112

beforeEach(function () {
    FakeSatusehat::register();
    $this->tenant = $this->createTenant('klinik-melati');
    $this->connectSatusehat($this->tenant);
});

afterEach(fn () => FakeSatusehat::up());

/** Pasien tertunda dengan riwayat pencarian tertentu. */
function pendingPatient(Tenant $tenant, array $attributes = []): Patient
{
    return $tenant->run(fn () => Patient::factory()->create($attributes + ['ihs_pending_reason' => IhsPendingReason::NotFound]));
}

function retryIhs(Tenant $tenant, ?int $limit = null): App\Support\Patients\IhsRetryReport
{
    return $tenant->run(fn () => app(IhsRetrier::class)->run($limit));
}

function reloadPatient(Tenant $tenant, Patient $patient): Patient
{
    return $tenant->run(fn () => $patient->fresh());
}

// ─── Jadwal ──────────────────────────────────────────────────────────────

it('menjadwalkan 1 jam, 6 jam, 24 jam, lalu harian, dan berhenti sebelum melewati 14 hari', function () {
    $schedule = new IhsRetrySchedule;

    expect([$schedule->delayAfter(1), $schedule->delayAfter(2), $schedule->delayAfter(3), $schedule->delayAfter(9)])
        ->toBe([60, 360, 1440, 1440]);

    // Percobaan ke-16 jatuh 1 + 6 + 24 + 12 × 24 jam = 319 jam (13,3 hari)
    // setelah yang pertama; ke-17 akan jatuh di 343 jam, lewat 14 hari.
    expect($schedule->maxAttempts())->toBe(16);

    config(['satusehat.ihs_retry.give_up_after_days' => 2]);
    expect((new IhsRetrySchedule)->maxAttempts())->toBe(4); // 0 → 1 j → 7 j → 31 j; berikutnya 55 j
});

it('memilih hanya pasien tertunda yang jatuh tempo, yang paling lama menunggu dulu', function () {
    $this->travelTo('2026-06-10 08:00:00');
    $at = fn (int $minutes) => now()->subMinutes($minutes);

    $p = fn (array $attrs) => pendingPatient($this->tenant, $attrs)->medical_record_number;

    $neverChecked = $p(['ihs_pending_reason' => IhsPendingReason::NotChecked, 'ihs_attempts' => 0, 'ihs_checked_at' => null]);
    $afterOneHour = $p(['ihs_attempts' => 1, 'ihs_checked_at' => $at(61)]);
    $p(['ihs_attempts' => 1, 'ihs_checked_at' => $at(59)]);                 // belum
    $afterSixHours = $p(['ihs_attempts' => 2, 'ihs_checked_at' => $at(360)]);
    $p(['ihs_attempts' => 2, 'ihs_checked_at' => $at(300)]);                    // belum
    $daily = $p(['ihs_attempts' => 9, 'ihs_checked_at' => $at(25 * 60), 'ihs_pending_reason' => IhsPendingReason::Unreachable]);
    $p(['ihs_attempts' => 9, 'ihs_checked_at' => $at(23 * 60)]);                   // belum
    $p(['ihs_attempts' => 16, 'ihs_checked_at' => $at(30 * 1440)]);                   // jatah habis
    $p(['ihs_attempts' => 1, 'ihs_checked_at' => $at(2 * 1440), 'ihs_pending_reason' => IhsPendingReason::NameMismatch]);
    $p(['ihs_attempts' => 1, 'ihs_checked_at' => $at(2 * 1440), 'ihs_pending_reason' => IhsPendingReason::Ambiguous]);
    $p(['ihs_attempts' => 1, 'ihs_checked_at' => $at(2 * 1440), 'ihs_pending_reason' => IhsPendingReason::IhsInUse]);
    $this->tenant->run(fn () => Patient::factory()->verified()->create());
    $this->tenant->run(fn () => Patient::factory()->temporary()->create());

    $due = $this->tenant->run(fn () => app(IhsRetrySchedule::class)->due()->pluck('medical_record_number')->all());

    expect($due)->toBe([$neverChecked, $daily, $afterSixHours, $afterOneHour]);
});

it('menghitung kapan pasien dicari ulang, sama dengan pilihan di SQL', function () {
    $this->travelTo('2026-06-10 08:00:00');
    $schedule = new IhsRetrySchedule;
    $patient = pendingPatient($this->tenant, ['ihs_attempts' => 2, 'ihs_checked_at' => now()]);

    // Cast tanggal dibaca di dalam konteks klinik.
    $this->tenant->run(fn () => expect($schedule->nextAttemptAt($patient)?->toDateTimeString())->toBe('2026-06-10 14:00:00'));

    $this->travel(359)->minutes();
    $this->tenant->run(fn () => expect($schedule->due()->count())->toBe(0));
    $this->travel(1)->minutes();
    $this->tenant->run(fn () => expect($schedule->due()->count())->toBe(1));

    $patient->ihs_pending_reason = IhsPendingReason::NameMismatch;
    $this->tenant->run(fn () => expect($schedule->nextAttemptAt($patient))->toBeNull());
});

// ─── Pencarian ulang ─────────────────────────────────────────────────────

it('memverifikasi pasien yang kini ditemukan dan namanya cocok', function () {
    $patient = pendingPatient($this->tenant, ['nik' => ARDIANTO, 'name' => 'Ardianto Putra', 'ihs_attempts' => 1, 'ihs_checked_at' => now()->subHours(2)]);

    $report = retryIhs($this->tenant);

    $fresh = reloadPatient($this->tenant, $patient);
    expect($report->verified)->toBe(1)
        ->and($fresh->identity_status)->toBe(IdentityStatus::Verified)
        ->and($fresh->ihs_number)->toBe('P02478375538')
        ->and($fresh->ihs_pending_reason)->toBeNull()
        ->and($fresh->ihs_attempts)->toBe(2);

    // Tercatat sebagai perubahan oleh sistem (tanpa aktor), tanpa nama pasien.
    $this->tenant->run(function () {
        $log = AuditLog::query()->where('event', AuditEvent::Updated)->where('auditable_type', (new Patient)->getMorphClass())->sole();
        expect($log->actor_id)->toBeNull()
            ->and($log->new_values)->toMatchArray(['identity_status' => 'verified', 'ihs_number' => 'P02478375538'])
            ->and(json_encode($log->toArray()))->not->toContain('Ardianto');
    });
});

it('memakai aturan pencocokan yang sama dengan pendaftaran', function (array $attributes, IhsPendingReason $expected) {
    if ($expected === IhsPendingReason::IhsInUse) {
        $this->tenant->run(fn () => Patient::factory()->verified('P02478375538')->create());
    }

    $patient = pendingPatient($this->tenant, $attributes + ['ihs_attempts' => 1, 'ihs_checked_at' => now()->subDay()]);

    retryIhs($this->tenant);

    $fresh = reloadPatient($this->tenant, $patient);
    expect($fresh->identity_status)->toBe(IdentityStatus::IhsPending)
        ->and($fresh->ihs_number)->toBeNull()
        ->and($fresh->ihs_pending_reason)->toBe($expected)
        ->and($fresh->ihs_attempts)->toBe(2);
})->with([
    'tidak ditemukan' => [['nik' => '9271060312009999'], IhsPendingReason::NotFound],
    'nama tidak cocok' => [['nik' => ARDIANTO, 'name' => 'Budi Santoso'], IhsPendingReason::NameMismatch],
    'IHS sudah dipakai' => [['nik' => ARDIANTO, 'name' => 'Ardianto Putra'], IhsPendingReason::IhsInUse],
]);

it('berhenti tanpa menyentuh pasien kalau SATUSEHAT tidak terjangkau', function () {
    $patients = collect([ARDIANTO, CLAUDIA])->map(fn ($nik) => pendingPatient($this->tenant, ['nik' => $nik, 'ihs_attempts' => 3, 'ihs_checked_at' => now()->subDays(2)]));
    FakeSatusehat::down();

    $report = retryIhs($this->tenant);

    // Jatah percobaan tidak boleh habis karena SATUSEHAT mati semalam.
    expect($report->stoppedBecause)->toBe('unreachable')
        ->and($report->attempted())->toBe(0);
    $patients->each(fn ($p) => expect(reloadPatient($this->tenant, $p)->ihs_attempts)->toBe(3));

    // Hanya satu NIK yang sempat dicoba sebelum jalan dihentikan.
    $this->tenant->run(fn () => expect(App\Models\SatusehatPayloadArchive::count())->toBeLessThanOrEqual(1));
});

it('berhenti tanpa menyentuh pasien kalau kredensial klinik ditolak', function () {
    $this->tenant->satusehatCredentials()->sole()->update(['client_secret' => 'rahasia-salah']);
    $patient = pendingPatient($this->tenant, ['nik' => ARDIANTO]);

    expect(retryIhs($this->tenant)->stoppedBecause)->toBe('invalid_credentials')
        ->and(reloadPatient($this->tenant, $patient)->ihs_attempts)->toBe(0);
});

it('membatasi jumlah pencarian per klinik per jalan, sisanya didahulukan di jalan berikutnya', function () {
    $this->travelTo('2026-06-10 08:00:00');
    $patients = collect(range(1, 5))->map(fn ($n) => pendingPatient($this->tenant, ['ihs_attempts' => 3, 'ihs_checked_at' => now()->subDays(2)->addMinutes($n)]));

    expect(retryIhs($this->tenant, limit: 3)->attempted())->toBe(3);
    expect($patients->map(fn ($p) => reloadPatient($this->tenant, $p)->ihs_attempts)->all())->toBe([4, 4, 4, 3, 3]);

    expect(retryIhs($this->tenant, limit: 3)->attempted())->toBe(2);
    expect($patients->map(fn ($p) => reloadPatient($this->tenant, $p)->ihs_attempts)->all())->toBe([4, 4, 4, 4, 4]);
});

it('tidak menimpa pasien yang diubah petugas selama pencarian berjalan', function (array $change) {
    $patient = pendingPatient($this->tenant, ['nik' => ARDIANTO, 'name' => 'Ardianto Putra']);

    // Tepat saat permintaan ke SATUSEHAT dikirim, petugas mengubah pasien itu.
    Event::listen(RequestSending::class, function () use ($patient, $change) {
        DB::table('patients')->where('id', $patient->id)->update($change);
    });

    $report = retryIhs($this->tenant);

    $fresh = reloadPatient($this->tenant, $patient);
    expect($report->skipped)->toBe(1)
        ->and($fresh->ihs_attempts)->toBe(0)
        ->and($fresh->ihs_number)->toBe($change['ihs_number'] ?? null);
})->with([
    'NIK diamandemen' => [['nik' => CLAUDIA]],
    'diverifikasi manual' => [['identity_status' => 'verified', 'ihs_number' => 'P09999999999', 'ihs_pending_reason' => null]],
]);

it('tidak memulai pencarian baru setelah anggaran waktu satu jalan habis', function () {
    config(['satusehat.ihs_retry.max_seconds' => 0]);
    $patient = pendingPatient($this->tenant, ['nik' => ARDIANTO, 'name' => 'Ardianto Putra']);

    $report = retryIhs($this->tenant);

    expect($report->outOfTime)->toBeTrue()
        ->and($report->attempted())->toBe(0)
        ->and(reloadPatient($this->tenant, $patient)->ihs_attempts)->toBe(0);
});

// ─── Scheduler ───────────────────────────────────────────────────────────

it('men-dispatch satu job per klinik aktif yang punya kredensial', function () {
    Queue::fake();
    $tanpaKredensial = $this->createTenant('klinik-kenanga');
    $ditangguhkan = $this->createTenant('klinik-mawar');
    $this->connectSatusehat($ditangguhkan);
    $ditangguhkan->update(['status' => TenantStatus::Suspended]);

    $this->artisan('satusehat:retry-ihs')->assertSuccessful();

    // Hanya klinik-melati: klinik-kenanga tanpa kredensial, klinik-mawar ditangguhkan.
    Queue::assertPushed(RetryPendingIhs::class, 1);
    expect($tanpaKredensial->satusehatCredential())->toBeNull();
});

it('tidak menggandakan job klinik yang sama selama yang pertama belum selesai', function () {
    Queue::fake();

    $this->artisan('satusehat:retry-ihs')->assertSuccessful();
    $this->artisan('satusehat:retry-ihs')->assertSuccessful();

    Queue::assertPushed(RetryPendingIhs::class, 1);
});

it('menjalankan pencarian ulang langsung untuk satu klinik dengan --sync', function () {
    $patient = pendingPatient($this->tenant, ['nik' => ARDIANTO, 'name' => 'Ardianto Putra']);

    $this->artisan('satusehat:retry-ihs', ['--tenant' => 'klinik-melati', '--sync' => true])
        ->expectsOutputToContain('1 terverifikasi')
        ->assertSuccessful();

    expect(reloadPatient($this->tenant, $patient)->identity_status)->toBe(IdentityStatus::Verified);
});

// ─── Daftar "perlu tindakan" & detail pasien ────────────────────────────

it('menampilkan pasien yang butuh petugas di filter "perlu tindakan"', function () {
    $mismatch = pendingPatient($this->tenant, ['ihs_pending_reason' => IhsPendingReason::NameMismatch]);
    $exhausted = pendingPatient($this->tenant, ['ihs_attempts' => 16, 'ihs_checked_at' => now()->subDay()]);
    pendingPatient($this->tenant, ['ihs_attempts' => 2, 'ihs_checked_at' => now()]); // masih dicari otomatis
    $this->tenant->run(fn () => Patient::factory()->verified()->create());

    $this->actingAs($this->createTenantUser($this->tenant, 'registrar'))
        ->get($this->tenantUrl($this->tenant, '/patients?status=needs_action'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p
            ->where('patients.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$mismatch->id, $exhausted->id])->sort()->values()->all()
                && collect($rows)->every(fn ($row) => $row['identityStatus']['needsReview'] === true)));
});

it('menampilkan jadwal pencarian ulang berikutnya di detail pasien', function () {
    $this->travelTo('2026-06-10 08:00:00');
    $scheduled = pendingPatient($this->tenant, ['ihs_attempts' => 1, 'ihs_checked_at' => now()]);
    $stopped = pendingPatient($this->tenant, ['ihs_attempts' => 16, 'ihs_checked_at' => now()]);
    $registrar = $this->createTenantUser($this->tenant, 'registrar');

    $this->actingAs($registrar)->get($this->tenantUrl($this->tenant, "/patients/{$scheduled->id}"))
        ->assertInertia(fn (AssertableInertia $p) => $p
            ->where('patient.ihsNextAttemptAt', now()->addHour()->toIso8601String())
            ->where('patient.ihsRetryStopped', false)
            ->where('patient.identityStatus.needsReview', false));

    $this->freshProcess();
    $this->actingAs($registrar)->get($this->tenantUrl($this->tenant, "/patients/{$stopped->id}"))
        ->assertInertia(fn (AssertableInertia $p) => $p
            ->where('patient.ihsNextAttemptAt', null)
            ->where('patient.ihsRetryStopped', true)
            ->where('patient.identityStatus.needsReview', true));
});

// ─── Cari ulang manual & amandemen nama ─────────────────────────────────

function amendPatientVia($test, Tenant $tenant, $user, Patient $patient, array $changes)
{
    $data = $tenant->run(fn () => [
        'nik' => $patient->nik,
        'name' => $patient->name,
        'birth_date' => $patient->fresh()->birth_date->toDateString(),
        'sex' => $patient->sex->value,
        'mother_name' => $patient->mother_name,
        'address' => $patient->address,
        'phone' => $patient->phone,
    ]);

    return $test->actingAs($user)
        ->from($test->tenantUrl($tenant, "/patients/{$patient->id}/edit"))
        ->put($test->tenantUrl($tenant, "/patients/{$patient->id}"), array_merge($data, $changes, ['reason' => 'Salah ketik saat pendaftaran, dicocokkan dengan KTP']));
}

it('mencari ulang satu pasien dari tombol di detail pasien, tercatat atas nama petugas', function () {
    // Jatah otomatis sudah habis, alasannya perlu ditinjau: petugas tetap boleh mencoba.
    $patient = pendingPatient($this->tenant, ['nik' => ARDIANTO, 'name' => 'Ardianto Putra', 'ihs_attempts' => 16, 'ihs_pending_reason' => IhsPendingReason::Ambiguous]);
    $registrar = $this->createTenantUser($this->tenant, 'registrar');

    $this->actingAs($registrar)
        ->post($this->tenantUrl($this->tenant, "/patients/{$patient->id}/ihs-lookup"))
        ->assertSessionHas('success', 'Nomor IHS terpasang: P02478375538.');

    $this->tenant->run(function () use ($patient, $registrar) {
        expect($patient->fresh()->identity_status)->toBe(IdentityStatus::Verified)
            ->and($patient->fresh()->ihs_attempts)->toBe(17);

        $log = AuditLog::query()->where('event', AuditEvent::Updated)->where('auditable_type', (new Patient)->getMorphClass())->sole();
        expect($log->actor_id)->toBe($registrar->id);
    });
});

it('memberi tahu alasan bila pencarian manual masih belum berhasil', function () {
    $patient = pendingPatient($this->tenant, ['nik' => ARDIANTO, 'name' => 'Budi Santoso']);

    $this->actingAs($this->createTenantUser($this->tenant, 'registrar'))
        ->post($this->tenantUrl($this->tenant, "/patients/{$patient->id}/ihs-lookup"))
        ->assertSessionHas('error', 'Masih tertunda: Nama tidak cocok dengan data SATUSEHAT.');

    expect(reloadPatient($this->tenant, $patient)->ihs_pending_reason)->toBe(IhsPendingReason::NameMismatch)
        ->and(reloadPatient($this->tenant, $patient)->ihs_attempts)->toBe(1);
});

it('tidak menyentuh pasien bila SATUSEHAT tidak terjangkau saat dicari manual', function () {
    $patient = pendingPatient($this->tenant, ['nik' => ARDIANTO, 'name' => 'Ardianto Putra', 'ihs_attempts' => 3]);
    FakeSatusehat::down();

    $this->actingAs($this->createTenantUser($this->tenant, 'registrar'))
        ->post($this->tenantUrl($this->tenant, "/patients/{$patient->id}/ihs-lookup"))
        ->assertSessionHas('error', fn (string $m) => str_ends_with($m, 'Status pasien tidak berubah.'));

    expect(reloadPatient($this->tenant, $patient)->ihs_attempts)->toBe(3);
});

it('menolak pencarian manual untuk pasien yang tidak tertunda dan bagi yang tidak berhak mengubah pasien', function () {
    $verified = $this->tenant->run(fn () => Patient::factory()->verified()->create());
    $pending = pendingPatient($this->tenant, ['nik' => ARDIANTO, 'name' => 'Ardianto Putra']);

    $this->actingAs($this->createTenantUser($this->tenant, 'registrar'))
        ->post($this->tenantUrl($this->tenant, "/patients/{$verified->id}/ihs-lookup"))
        ->assertSessionHas('error', 'Pasien ini tidak sedang menunggu nomor IHS.');

    $this->freshProcess();
    $this->actingAs($this->createTenantUser($this->tenant, 'nurse'))
        ->post($this->tenantUrl($this->tenant, "/patients/{$pending->id}/ihs-lookup"))
        ->assertForbidden();

    expect(reloadPatient($this->tenant, $pending)->ihs_attempts)->toBe(0);
});

it('mengembalikan pasien nama-tidak-cocok ke jadwal pencarian ulang setelah namanya diamandemen', function () {
    $patient = pendingPatient($this->tenant, [
        'nik' => ARDIANTO, 'name' => 'Budi Santoso',
        'ihs_pending_reason' => IhsPendingReason::NameMismatch, 'ihs_attempts' => 4, 'ihs_checked_at' => now()->subDay(),
    ]);
    $registrar = $this->createTenantUser($this->tenant, 'registrar');

    // Mengubah alamat saja tidak mengubah apa pun tentang kecocokan nama.
    amendPatientVia($this, $this->tenant, $registrar, $patient, ['address' => 'Jl. Baru No. 1'])->assertSessionHasNoErrors();
    expect(reloadPatient($this->tenant, $patient)->ihs_pending_reason)->toBe(IhsPendingReason::NameMismatch);

    amendPatientVia($this, $this->tenant, $registrar, $patient, ['name' => 'Ardianto Putra'])->assertSessionHasNoErrors();

    $fresh = reloadPatient($this->tenant, $patient);
    expect($fresh->ihs_pending_reason)->toBe(IhsPendingReason::NotChecked)
        ->and($fresh->ihs_attempts)->toBe(0)
        ->and($fresh->ihs_checked_at)->toBeNull();

    // Jalan berikutnya langsung mencarinya, dan kali ini cocok.
    expect(retryIhs($this->tenant)->verified)->toBe(1)
        ->and(reloadPatient($this->tenant, $patient)->ihs_number)->toBe('P02478375538');
});

it('tidak mengubah alasan tertunda lain saat nama diamandemen', function () {
    $patient = pendingPatient($this->tenant, [
        'nik' => ARDIANTO, 'name' => 'Budi Santoso',
        'ihs_pending_reason' => IhsPendingReason::Ambiguous, 'ihs_attempts' => 2, 'ihs_checked_at' => now()->subDay(),
    ]);

    amendPatientVia($this, $this->tenant, $this->createTenantUser($this->tenant, 'registrar'), $patient, ['name' => 'Ardianto Putra'])
        ->assertSessionHasNoErrors();

    // Ambigu bukan soal nama: tetap menunggu ditinjau, jatahnya tidak di-reset.
    expect(reloadPatient($this->tenant, $patient)->ihs_pending_reason)->toBe(IhsPendingReason::Ambiguous)
        ->and(reloadPatient($this->tenant, $patient)->ihs_attempts)->toBe(2);
});

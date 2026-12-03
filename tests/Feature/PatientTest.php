<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\ConsentMethod;
use App\Enums\IdentityStatus;
use App\Exceptions\HardDeleteForbiddenException;
use App\Exceptions\InvalidNikException;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Tenant;
use App\Support\Patients\MedicalRecordNumberGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
|--------------------------------------------------------------------------
| S2-03 — Skema pasien, nomor rekam medis, persetujuan
|--------------------------------------------------------------------------
*/

function setTenantSetting(Tenant $tenant, string $key, mixed $value): Tenant
{
    $tenant->settings()->updateOrCreate(['key' => $key], ['value' => $value]);

    return $tenant->refresh()->load('settings');
}

// ─── Nomor rekam medis ───────────────────────────────────────────────────

it('memberi nomor rekam medis berurutan dengan format bawaan', function () {
    $tenant = $this->createTenant('klinik-melati');
    $this->travelTo('2026-06-01 09:00:00 Asia/Makassar');

    $numbers = $tenant->run(fn () => [
        Patient::factory()->create()->medical_record_number,
        Patient::factory()->create()->medical_record_number,
    ]);

    expect($numbers)->toBe(['RM-2026-00001', 'RM-2026-00002']);
});

it('memulai nomor urut baru di tahun baru menurut jam dinding klinik, bukan UTC', function () {
    $tenant = $this->createTenant('klinik-melati');

    // 31 Desember 23.30 WITA = 15.30 UTC: masih 2026 di mana pun.
    $this->travelTo('2026-12-31 23:30:00 Asia/Makassar');
    $last2026 = $tenant->run(fn () => Patient::factory()->create()->medical_record_number);

    // 1 Januari 00.30 WITA = 31 Desember 16.30 UTC: server masih 2026, klinik sudah 2027.
    $this->travelTo('2027-01-01 00:30:00 Asia/Makassar');
    expect(now('UTC')->year)->toBe(2026);
    $first2027 = $tenant->run(fn () => Patient::factory()->create()->medical_record_number);

    expect($last2026)->toBe('RM-2026-00001')
        ->and($first2027)->toBe('RM-2027-00001');
});

it('mengikuti format nomor rekam medis milik klinik', function () {
    $tenant = setTenantSetting($this->createTenant('klinik-melati'), 'patient.mrn_format', 'MLT{SEQ:6}');

    expect($tenant->run(fn () => Patient::factory()->create()->medical_record_number))->toBe('MLT000001');
});

it('menolak format nomor rekam medis tanpa nomor urut yang sah', function (string $format) {
    expect(fn () => MedicalRecordNumberGenerator::assertValidFormat($format))->toThrow(InvalidArgumentException::class);
})->with(['RM-{YYYY}', 'RM-{SEQ:2}', 'RM-{SEQ:5}-{SEQ:5}', 'RM-{BULAN}-{SEQ:5}']);

it('tidak pernah menerbitkan nomor rekam medis yang sama walau banyak proses menyimpan bersamaan', function () {
    // Proses PHP sungguhan yang berjalan paralel, masing-masing dengan
    // koneksi MySQL sendiri — bukan simulasi di satu proses.
    $tenant = $this->createTenant('klinik-melati');
    $script = base_path('tests/Fixtures/next_medical_record_numbers.php');

    $results = Process::pool(function ($pool) use ($tenant, $script) {
        foreach (range(1, 8) as $i) {
            $pool->command(['php', $script, $tenant->id, '5']);
        }
    })->start()->wait();

    $numbers = $results->collect()
        ->each(fn ($result) => expect($result->successful())->toBeTrue($result->errorOutput()))
        ->flatMap(fn ($result) => array_filter(explode(PHP_EOL, trim($result->output()))));

    $year = now('Asia/Makassar')->year;
    expect($numbers)->toHaveCount(40)
        ->and($numbers->unique())->toHaveCount(40)
        ->and($numbers->sort()->values()->all())
        ->toBe(collect(range(1, 40))->map(fn ($n) => sprintf('RM-%d-%05d', $year, $n))->all());
});

// ─── Tanpa hard delete ───────────────────────────────────────────────────

it('menolak penghapusan pasien di model dan di level database', function () {
    $tenant = $this->createTenant('klinik-melati');

    $tenant->run(function () {
        $patient = Patient::factory()->create();
        $patient->consents()->create([
            'text_version' => '2026-12',
            'method' => ConsentMethod::Initial,
            'recorded_at' => now(),
        ]);

        expect(fn () => $patient->delete())->toThrow(HardDeleteForbiddenException::class);

        // Query mentah melewati Eloquent: ditolak oleh hak MySQL runtime.
        expectDenied(fn () => DB::table('patients')->delete());
        expectDenied(fn () => DB::table('patient_consents')->delete());
        // Persetujuan juga tidak bisa diubah — perubahan adalah baris baru.
        expectDenied(fn () => DB::table('patient_consents')->update(['method' => 'signature']));
        expectDenied(fn () => DB::table('sequences')->delete());

        expect(Patient::count())->toBe(1);
    });
});

// ─── Invarian identitas ──────────────────────────────────────────────────

it('menjaga invarian identitas pasien di model', function (array $attributes, string $exception, string $message) {
    $tenant = $this->createTenant('klinik-melati');

    $tenant->run(fn () => expect(fn () => Patient::factory()->create($attributes))->toThrow($exception, $message));
    $tenant->run(fn () => expect(Patient::count())->toBe(0));
})->with([
    'NIK tidak valid' => [['nik' => '9934567890123456'], InvalidNikException::class, 'Kode provinsi'],
    'terverifikasi tanpa IHS' => [['identity_status' => IdentityStatus::Verified, 'ihs_number' => null], InvalidArgumentException::class, 'nomor IHS'],
    'sementara dengan NIK' => [['identity_status' => IdentityStatus::Temporary, 'temporary_reason' => 'WNA'], InvalidArgumentException::class, 'tanpa NIK'],
    'sementara tanpa alasan' => [['identity_status' => IdentityStatus::Temporary, 'nik' => null], InvalidArgumentException::class, 'alasannya wajib'],
    'IHS tertunda tanpa NIK' => [['nik' => null], InvalidArgumentException::class, 'membutuhkan NIK'],
]);

it('menyimpan pasien tanpa NIK sebagai identitas sementara', function () {
    $tenant = $this->createTenant('klinik-melati');

    $patient = $tenant->run(fn () => Patient::factory()->temporary('Bayi baru lahir, belum punya NIK')->create());

    expect($patient->nik)->toBeNull()
        ->and($patient->identity_status)->toBe(IdentityStatus::Temporary);
});

it('menolak NIK ganda di satu klinik', function () {
    $tenant = $this->createTenant('klinik-melati');

    $tenant->run(function () {
        $first = Patient::factory()->create();

        expect(fn () => Patient::factory()->create(['nik' => $first->nik]))->toThrow(QueryException::class);
    });
});

it('mencatat pasien baru di jejak audit tanpa nama di labelnya', function () {
    $tenant = $this->createTenant('klinik-melati');

    $tenant->run(function () {
        $patient = Patient::factory()->create(['name' => 'Budi Santoso']);
        $audit = AuditLog::where('event', AuditEvent::Created)->where('auditable_type', Patient::class)->sole();

        expect($audit->auditable_label)->toBe('Pasien '.$patient->medical_record_number)
            ->and($audit->auditable_id)->toBe($patient->id);
    });
});

it('membuat id pasien UUID v7 yang berurutan menurut waktu', function () {
    $tenant = $this->createTenant('klinik-melati');

    [$first, $second] = $tenant->run(fn () => [Patient::factory()->create()->id, Patient::factory()->create()->id]);

    expect($first[14])->toBe('7')
        ->and(strcmp($first, $second))->toBeLessThan(0);
});

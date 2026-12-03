<?php

declare(strict_types=1);

use App\Enums\Sex;
use App\Exceptions\InvalidNikException;
use App\Support\Patients\Nik;
use App\Support\Satusehat\FakeSatusehat;
use Carbon\CarbonImmutable;

/*
|--------------------------------------------------------------------------
| S2-03 — Struktur NIK (FR-M1.1)
|--------------------------------------------------------------------------
|
| NIK tidak punya checksum; yang diuji adalah strukturnya.
|
*/

$today = CarbonImmutable::create(2026, 12, 4);

it('membaca tanggal lahir dan jenis kelamin laki-laki dari NIK', function () use ($today) {
    $nik = Nik::parse('7371011508900001', $today);

    expect($nik->birthDate->toDateString())->toBe('1990-08-15')
        ->and($nik->sex)->toBe(Sex::Male)
        ->and($nik->regionCode)->toBe('737101')
        ->and($nik->provinceName())->toBe('Sulawesi Selatan');
});

it('membaca tanggal lahir perempuan yang ditambah 40', function () use ($today) {
    $nik = Nik::parse('7371015508900002', $today);

    expect($nik->birthDate->toDateString())->toBe('1990-08-15')
        ->and($nik->sex)->toBe(Sex::Female);
});

it('memilih abad sehingga tanggal lahir tidak di masa depan', function () use ($today) {
    expect(Nik::parse('7371010101250001', $today)->birthDate->year)->toBe(2025)
        ->and(Nik::parse('7371010101300001', $today)->birthDate->year)->toBe(1930);
});

it('menerima kesepuluh NIK pasien uji resmi sandbox SATUSEHAT', function (string $nik) use ($today) {
    expect(Nik::parse($nik, $today)->value)->toBe($nik);
})->with(array_map('strval', array_keys(FakeSatusehat::SANDBOX_PATIENTS)));

it('menolak NIK yang strukturnya tidak valid', function (string $nik, string $message) use ($today) {
    expect(fn () => Nik::parse($nik, $today))->toThrow(InvalidNikException::class, $message);
})->with([
    'kurang digit' => ['737101150890001', '16 digit'],
    'ada huruf' => ['73710115089000A1', '16 digit'],
    'provinsi tak dikenal' => ['9971011508900001', 'Kode provinsi 99'],
    'kabupaten 00' => ['7300011508900001', 'kabupaten/kota atau kecamatan'],
    'tanggal 32' => ['7371013208900001', 'Tanggal lahir'],
    'tanggal perempuan 72' => ['7371017208900001', 'Tanggal lahir'],
    'bulan 13' => ['7371011513900001', 'Tanggal lahir'],
    '30 Februari' => ['7371013002900001', 'Tanggal lahir'],
    'nomor urut 0000' => ['7371011508900000', 'Nomor urut'],
]);

it('menolak tanggal lahir di masa depan pada tahun berjalan', function () use ($today) {
    // 15 Desember 2026 — tahun yang sama, tetapi belum terjadi.
    expect(fn () => Nik::parse('7371011512260001', $today))->toThrow(InvalidNikException::class, 'masa depan');
});

it('mengabaikan spasi saat membaca NIK', function () use ($today) {
    expect(Nik::parse('7371 0115 0890 0001', $today)->value)->toBe('7371011508900001');
});

it('menyamarkan NIK kecuali empat digit terakhir', function () {
    expect(Nik::mask('7371011508900001'))->toBe('************0001');
});

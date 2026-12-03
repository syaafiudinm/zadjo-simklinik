<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Enums\Sex;
use App\Exceptions\InvalidNikException;
use Carbon\CarbonImmutable;

/**
 * NIK (Nomor Induk Kependudukan), FR-M1.1.
 *
 * NIK TIDAK punya digit checksum. Strukturnya:
 *
 *     PP KK CC  DD MM YY  NNNN
 *     wilayah   lahir     urut
 *
 * - PP provinsi, KK kabupaten/kota, CC kecamatan (kode Kemendagri);
 * - DD tanggal lahir, ditambah 40 untuk perempuan;
 * - MM bulan, YY dua digit tahun;
 * - NNNN nomor urut, dimulai dari 0001.
 *
 * Yang bisa dipastikan di sini hanya strukturnya. Keaslian NIK — apakah
 * benar milik orang ini — hanya bisa dikonfirmasi lewat pencarian SATUSEHAT.
 * Karena itu tanggal lahir dan jenis kelamin hasil turunan NIK hanya SARAN:
 * ketidakcocokan dengan data yang diisi petugas adalah peringatan, bukan
 * penolakan (data uji resmi SATUSEHAT pun tidak cocok, lihat
 * docs/satusehat-sandbox.md).
 *
 * Kode wilayah divalidasi sampai tingkat provinsi. Kabupaten dan kecamatan
 * butuh master wilayah Kemendagri yang akan hidup di master data pusat.
 */
final readonly class Nik
{
    /** Kode provinsi Kemendagri, termasuk empat provinsi Papua hasil pemekaran 2022. */
    public const PROVINCES = [
        '11' => 'Aceh', '12' => 'Sumatera Utara', '13' => 'Sumatera Barat', '14' => 'Riau',
        '15' => 'Jambi', '16' => 'Sumatera Selatan', '17' => 'Bengkulu', '18' => 'Lampung',
        '19' => 'Kepulauan Bangka Belitung', '21' => 'Kepulauan Riau',
        '31' => 'DKI Jakarta', '32' => 'Jawa Barat', '33' => 'Jawa Tengah', '34' => 'DI Yogyakarta',
        '35' => 'Jawa Timur', '36' => 'Banten',
        '51' => 'Bali', '52' => 'Nusa Tenggara Barat', '53' => 'Nusa Tenggara Timur',
        '61' => 'Kalimantan Barat', '62' => 'Kalimantan Tengah', '63' => 'Kalimantan Selatan',
        '64' => 'Kalimantan Timur', '65' => 'Kalimantan Utara',
        '71' => 'Sulawesi Utara', '72' => 'Sulawesi Tengah', '73' => 'Sulawesi Selatan',
        '74' => 'Sulawesi Tenggara', '75' => 'Gorontalo', '76' => 'Sulawesi Barat',
        '81' => 'Maluku', '82' => 'Maluku Utara',
        '91' => 'Papua', '92' => 'Papua Barat', '93' => 'Papua Selatan', '94' => 'Papua Tengah',
        '95' => 'Papua Pegunungan', '96' => 'Papua Barat Daya',
    ];

    private function __construct(
        public string $value,
        public string $regionCode,
        public CarbonImmutable $birthDate,
        public Sex $sex,
    ) {}

    /** @throws InvalidNikException */
    public static function parse(string $value, ?CarbonImmutable $today = null): self
    {
        $value = preg_replace('/\s+/', '', $value) ?? '';
        $today ??= CarbonImmutable::today();

        if (! preg_match('/^\d{16}$/', $value)) {
            throw new InvalidNikException('NIK harus 16 digit angka.');
        }

        $province = substr($value, 0, 2);
        if (! isset(self::PROVINCES[$province])) {
            throw new InvalidNikException("Kode provinsi {$province} pada NIK tidak dikenal.");
        }

        if (substr($value, 2, 2) === '00' || substr($value, 4, 2) === '00') {
            throw new InvalidNikException('Kode kabupaten/kota atau kecamatan pada NIK tidak valid.');
        }

        $day = (int) substr($value, 6, 2);
        $month = (int) substr($value, 8, 2);
        $yy = (int) substr($value, 10, 2);
        $sex = $day > 40 ? Sex::Female : Sex::Male;
        $day = $day > 40 ? $day - 40 : $day;

        // Dua digit tahun: abad dipilih supaya tanggal lahir tidak di masa depan.
        $year = 2000 + $yy > $today->year ? 1900 + $yy : 2000 + $yy;

        if (! checkdate($month, $day, $year)) {
            throw new InvalidNikException('Tanggal lahir pada NIK tidak valid.');
        }

        $birthDate = CarbonImmutable::create($year, $month, $day)->startOfDay();
        if ($birthDate->greaterThan($today)) {
            throw new InvalidNikException('Tanggal lahir pada NIK ada di masa depan.');
        }

        if (substr($value, 12, 4) === '0000') {
            throw new InvalidNikException('Nomor urut pada NIK tidak valid.');
        }

        return new self($value, substr($value, 0, 6), $birthDate, $sex);
    }

    public static function tryParse(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }

        try {
            return self::parse($value);
        } catch (InvalidNikException) {
            return null;
        }
    }

    /** NIK tersamar untuk log dan arsip: hanya empat digit terakhir yang terlihat. */
    public static function mask(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';

        return str_repeat('*', max(0, strlen($digits) - 4)).substr($digits, -4);
    }

    public function provinceName(): string
    {
        return self::PROVINCES[substr($this->value, 0, 2)];
    }
}

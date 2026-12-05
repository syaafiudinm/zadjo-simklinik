<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Models\Patient;
use Illuminate\Support\Collection;

/**
 * Deteksi pasien yang mungkin sama (FR-M1.6), di luar NIK identik.
 *
 * NIK identik ditolak keras (unik di database). Di sini yang dicari kasus
 * yang lolos dari itu: pasien pernah didaftarkan tanpa NIK (identitas
 * sementara) lalu datang lagi membawa NIK, atau NIK salah ketik satu digit.
 * Hasilnya PERINGATAN yang bisa dilewati petugas dengan konfirmasi — anak
 * kembar dan nama pasaran nyata adanya.
 *
 * "Mirip" = tanggal lahir sama, nama mirip, dan — kalau kedua sisi punya —
 * nama ibu juga mirip. Kandidat diambil dengan indeks `birth_date`, lalu
 * dibandingkan di PHP: satu tanggal lahir di satu klinik hanya puluhan baris.
 */
final class DuplicatePatientFinder
{
    private const NAME_THRESHOLD = 85.0;

    private const MOTHER_THRESHOLD = 80.0;

    private const LIMIT = 5;

    /** Sapaan dan gelar yang sering ikut diketik tapi bukan bagian nama. */
    private const HONORIFICS = ['tn', 'ny', 'nn', 'an', 'by', 'bayi', 'sdr', 'sdri', 'bpk', 'ibu', 'h', 'hj', 'dr', 'drg', 'ir', 'prof'];

    /** @return Collection<int, Patient> */
    public function find(string $name, string $birthDate, ?string $motherName): Collection
    {
        $name = self::normalize($name);
        $motherName = self::normalize($motherName);

        if ($name === '') {
            return collect();
        }

        return Patient::query()
            ->whereDate('birth_date', $birthDate)
            ->orderBy('created_at')
            ->get()
            ->filter(function (Patient $candidate) use ($name, $motherName) {
                if (self::similarity($name, self::normalize($candidate->name)) < self::NAME_THRESHOLD) {
                    return false;
                }

                $candidateMother = self::normalize($candidate->mother_name);

                return $motherName === '' || $candidateMother === ''
                    || self::similarity($motherName, $candidateMother) >= self::MOTHER_THRESHOLD;
            })
            ->take(self::LIMIT)
            ->values();
    }

    public static function normalize(?string $name): string
    {
        $words = preg_split('/\s+/u', mb_strtolower(preg_replace('/[^\p{L}\s]/u', ' ', (string) $name) ?? '')) ?: [];

        return implode(' ', array_filter($words, fn (string $word) => $word !== '' && ! in_array($word, self::HONORIFICS, true)));
    }

    /** Persentase kemiripan, tidak bergantung urutan kata ("Putra Ardianto" = "Ardianto Putra"). */
    private static function similarity(string $a, string $b): float
    {
        if ($a === $b) {
            return 100.0;
        }

        $sorted = fn (string $value) => implode(' ', collect(explode(' ', $value))->sort()->all());
        similar_text($sorted($a), $sorted($b), $percent);

        return $percent;
    }
}

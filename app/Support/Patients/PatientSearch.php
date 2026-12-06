<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Models\Builders\ClinicalBuilder;
use App\Models\Patient;

/**
 * Pencarian daftar pasien (S2-05, target < 500 ms — PRD §8.1).
 *
 * Satu kotak pencarian, ditafsirkan dari bentuk ketikannya, supaya petugas
 * tidak perlu memilih "cari berdasarkan apa":
 *
 *   16 digit            → NIK persis            (indeks unik `nik`)
 *   ≥ 6 digit           → awalan NIK, atau bagian nomor RM
 *   memuat angka        → bagian nomor RM       (RM-2026-00123, "00123")
 *   selain itu          → awalan setiap kata nama ("ami" menemukan "Siti Aminah")
 *
 * Tanggal lahir dan status identitas adalah filter terpisah yang bisa
 * digabung dengan apa pun di atas.
 *
 * Batas yang diketahui: pencarian nama per kata (`LIKE '% kata%'`) dan bagian
 * nomor RM tidak bisa memakai indeks B-tree, jadi MySQL memindai tabel pasien
 * satu klinik. Diukur di laptop dev dengan 50.000 pasien: terburuk ±40 ms
 * (lihat ARCHITECTURE §7.5). Klinik pratama jarang melewati angka itu; kalau
 * terlewati, ganti dengan indeks FULLTEXT ngram, bukan menambah syarat di sini.
 */
final class PatientSearch
{
    /** Nilai filter status: IHS tertunda yang butuh petugas (S2-08). */
    public const NEEDS_ACTION = 'needs_action';

    public function __construct(private readonly IhsRetrySchedule $ihsRetry) {}

    /**
     * @param  array{q?: string|null, birth_date?: string|null, status?: string|null}  $filters
     * @return ClinicalBuilder<Patient>
     */
    public function query(array $filters): ClinicalBuilder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $query = Patient::query();

        if ($term !== '') {
            $this->applyTerm($query, $term);
        }

        $query
            // Bukan whereDate(): DATE(birth_date) mematikan indeks kolom DATE ini.
            ->when($filters['birth_date'] ?? null, fn ($q, $date) => $q->where('birth_date', $date))
            ->when($filters['status'] ?? null, fn ($q, $status) => $status === self::NEEDS_ACTION
                ? $this->ihsRetry->applyNeedsAction($q)
                : $q->where('identity_status', $status));

        // Pencarian nama diurutkan menurut nama; selain itu yang terbaru dulu.
        // UUID v7 berurutan menurut waktu, jadi urut `id` = urut pendaftaran
        // tanpa indeks tambahan.
        return $term !== '' && ! preg_match('/\d/', $term)
            ? $query->orderBy('name')->orderByDesc('id')
            : $query->orderByDesc('id');
    }

    /** @param ClinicalBuilder<Patient> $query */
    private function applyTerm(ClinicalBuilder $query, string $term): void
    {
        $compact = preg_replace('/\s+/', '', $term) ?? '';

        if (preg_match('/^\d{16}$/', $compact)) {
            $query->where('nik', $compact);

            return;
        }

        if (preg_match('/^\d{6,15}$/', $compact)) {
            $query->where(fn ($q) => $q
                ->where('nik', 'like', self::escape($compact).'%')
                ->orWhere('medical_record_number', 'like', '%'.self::escape($compact).'%'));

            return;
        }

        if (preg_match('/\d/', $term)) {
            $query->where('medical_record_number', 'like', '%'.self::escape($compact).'%');

            return;
        }

        foreach (preg_split('/\s+/u', $term) ?: [] as $word) {
            $word = self::escape($word);
            $query->where(fn ($q) => $q
                ->where('name', 'like', $word.'%')
                ->orWhere('name', 'like', '% '.$word.'%'));
        }
    }

    private static function escape(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}

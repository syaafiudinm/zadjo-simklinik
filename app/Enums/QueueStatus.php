<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Status nomor antrian (FR-M2.5).
 *
 *     waiting ──► called ──► serving ──► done
 *        │          │
 *        │          ├──► no_show ──► waiting   (datang terlambat)
 *        └──────────┴──► cancelled
 *
 * Aturan transisi hidup di sini, bukan tersebar di controller, supaya layar
 * petugas (S2-07), display, dan job apa pun memakai aturan yang sama.
 */
enum QueueStatus: string
{
    case Waiting = 'waiting';
    case Called = 'called';
    case Serving = 'serving';
    case Done = 'done';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Menunggu',
            self::Called => 'Dipanggil',
            self::Serving => 'Dilayani',
            self::Done => 'Selesai',
            self::Cancelled => 'Batal',
            self::NoShow => 'Tidak hadir',
        };
    }

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Waiting => [self::Called, self::Cancelled],
            self::Called => [self::Serving, self::NoShow, self::Cancelled],
            self::Serving => [self::Done],
            // Pasien yang dipanggil tapi tidak ada sering muncul beberapa
            // menit kemudian. Ia kembali menunggu dengan nomor yang sama,
            // bukan nomor baru di belakang antrian.
            self::NoShow => [self::Waiting],
            self::Done, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }

    /** Masih memegang tempat di antrian hari ini. */
    public function isActive(): bool
    {
        return in_array($this, self::active(), true);
    }

    /** @return list<self> */
    public static function active(): array
    {
        return [self::Waiting, self::Called, self::Serving];
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

/** Alasan pasien didahulukan dalam antrian (FR-M2.7). */
enum QueuePriority: string
{
    case None = 'none';
    case Elderly = 'elderly';
    case Pregnant = 'pregnant';
    case Disability = 'disability';
    case Emergency = 'emergency';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Tanpa prioritas',
            self::Elderly => 'Lansia',
            self::Pregnant => 'Ibu hamil',
            self::Disability => 'Disabilitas',
            self::Emergency => 'Gawat darurat',
        };
    }

    /**
     * Urutan panggil: angka lebih kecil dipanggil lebih dulu. Gawat darurat
     * selalu di depan; prioritas lain setara satu sama lain, lalu urut nomor.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Emergency => 0,
            self::Elderly, self::Pregnant, self::Disability => 1,
            self::None => 2,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

/** Cara pasien menyatakan persetujuan pemrosesan datanya (FR-M1.8). */
enum ConsentMethod: string
{
    case Signature = 'signature';
    case Initial = 'initial';
    case VerbalWitnessed = 'verbal_witnessed';

    public function label(): string
    {
        return match ($this) {
            self::Signature => 'Tanda tangan',
            self::Initial => 'Paraf',
            self::VerbalWitnessed => 'Lisan, disaksikan petugas',
        };
    }
}

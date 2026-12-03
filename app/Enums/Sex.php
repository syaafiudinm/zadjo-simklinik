<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Jenis kelamin pasien. Nilai mengikuti `Patient.gender` FHIR, supaya tidak
 * ada tabel terjemahan saat dikirim ke SATUSEHAT.
 */
enum Sex: string
{
    case Male = 'male';
    case Female = 'female';

    public function label(): string
    {
        return match ($this) {
            self::Male => 'Laki-laki',
            self::Female => 'Perempuan',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Enums;

/** Status identitas pasien terhadap SATUSEHAT (FR-M1.2 – FR-M1.4). */
enum IdentityStatus: string
{
    /** Nomor IHS didapat dari SATUSEHAT. */
    case Verified = 'verified';

    /** Punya NIK, tetapi belum ditemukan / SATUSEHAT tidak terjangkau. Dicoba ulang terjadwal. */
    case IhsPending = 'ihs_pending';

    /** Tanpa NIK: bayi baru lahir, WNA, pasien tidak sadar. Wajib dilengkapi. */
    case Temporary = 'temporary';

    public function label(): string
    {
        return match ($this) {
            self::Verified => 'Terverifikasi SATUSEHAT',
            self::IhsPending => 'IHS tertunda',
            self::Temporary => 'Identitas sementara',
        };
    }
}

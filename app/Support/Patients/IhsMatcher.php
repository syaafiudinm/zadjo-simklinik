<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Models\Patient;
use App\Support\Satusehat\MaskedName;

/**
 * Keputusan memasang nomor IHS ke pasien — satu aturan untuk pendaftaran
 * (S2-04) dan pencarian ulang terjadwal (S2-08).
 *
 * IHS dipasang hanya kalau SEMUA syarat terpenuhi: SATUSEHAT menemukan tepat
 * satu rekam IHS, nama tersamarnya cocok dengan nama pasien, dan nomor itu
 * belum dipakai pasien lain di klinik ini. Selain itu pasien tetap
 * `ihs_pending` beserta alasannya. Salah pasang IHS berarti rekam medis
 * terkirim atas nama orang lain; tertunda hanya berarti ditinjau.
 */
final class IhsMatcher
{
    /**
     * @param  IhsPendingReason|null  $failure  alasan kalau pencarian tidak menghasilkan satu rekam IHS
     */
    public static function apply(Patient $patient, ?string $ihsNumber, ?string $maskedName, ?IhsPendingReason $failure = null): void
    {
        $reason = match (true) {
            $failure !== null => $failure,
            $ihsNumber === null => IhsPendingReason::NotFound,
            ! MaskedName::matches($maskedName, $patient->name) => IhsPendingReason::NameMismatch,
            Patient::query()->where('ihs_number', $ihsNumber)->exists() => IhsPendingReason::IhsInUse,
            default => null,
        };

        if ($reason === null) {
            $patient->identity_status = IdentityStatus::Verified;
            $patient->ihs_number = $ihsNumber;

            return;
        }

        $patient->identity_status = IdentityStatus::IhsPending;
        $patient->forceFill(['ihs_pending_reason' => $reason]);
    }
}

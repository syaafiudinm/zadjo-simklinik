<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Enums\ConsentMethod;
use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Exceptions\SatusehatException;
use App\Models\Patient;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Satusehat\MaskedName;
use App\Support\Satusehat\SatusehatClient;
use Illuminate\Support\Facades\DB;

/**
 * Pendaftaran pasien baru (S2-04, FR-M1.2 – FR-M1.4, FR-M1.8).
 *
 * Dua langkah yang sengaja dipisah menjadi dua request:
 *
 *  1. `lookup()` — dipanggil saat petugas menekan "Cari". Boleh lambat dan
 *     boleh gagal; tidak menulis apa pun ke database selain arsip transport
 *     SATUSEHAT (NIK tersamar, tanpa badan respons).
 *  2. `register()` — dipanggil saat Simpan. Tidak pernah memanggil SATUSEHAT,
 *     jadi SATUSEHAT yang mati tidak bisa menahan pendaftaran (AC M1).
 *     Hasil langkah 1 dibawa lewat NikLookupReceipt.
 */
final class PatientRegistrar
{
    public function __construct(private readonly DuplicatePatientFinder $duplicates) {}

    /**
     * Mencari NIK di klinik ini, lalu di SATUSEHAT kalau belum ada.
     *
     * @return array{patient: Patient}|array{receipt: NikLookupReceipt, message: string|null}
     */
    public function lookup(Nik $nik): array
    {
        $existing = Patient::query()->where('nik', $nik->value)->first();

        if ($existing !== null) {
            return ['patient' => $existing];
        }

        $tenantId = $this->tenant()->getTenantKey();

        try {
            $found = SatusehatClient::forCurrentTenant()->interactive()->searchPatientByNik($nik->value);
        } catch (SatusehatException $e) {
            $reason = IhsPendingReason::fromException($e);

            return [
                'receipt' => NikLookupReceipt::notFound($tenantId, $nik->value, $reason),
                // Pesan ambigu dari klien memuat nomor IHS orang lain; petugas
                // pendaftaran tidak butuh itu.
                'message' => $reason === IhsPendingReason::Ambiguous
                    ? 'NIK ini terhubung ke lebih dari satu nomor IHS aktif di SATUSEHAT. Pasien tetap bisa disimpan sebagai IHS tertunda dan akan ditinjau petugas rekam medis.'
                    : $e->getMessage(),
            ];
        }

        return [
            'receipt' => $found === null
                ? NikLookupReceipt::notFound($tenantId, $nik->value, IhsPendingReason::NotFound)
                : NikLookupReceipt::found($tenantId, $nik->value, $found->ihsNumber, $found->maskedName),
            'message' => null,
        ];
    }

    /**
     * @param  array{name: string, birth_date: string, sex: string, mother_name: ?string, address: ?string, phone: ?string}  $identity
     * @return \Illuminate\Support\Collection<int, Patient>
     */
    public function possibleDuplicates(array $identity): \Illuminate\Support\Collection
    {
        return $this->duplicates->find($identity['name'], $identity['birth_date'], $identity['mother_name']);
    }

    /**
     * Menyimpan pasien dan persetujuannya dalam satu transaksi.
     *
     * @param  array{name: string, birth_date: string, sex: string, mother_name: ?string, address: ?string, phone: ?string}  $identity
     */
    public function register(
        array $identity,
        ?Nik $nik,
        ?string $temporaryReason,
        ?NikLookupReceipt $receipt,
        ConsentMethod $consentMethod,
        string $consentVersion,
        User $recordedBy,
    ): Patient {
        return DB::transaction(function () use ($identity, $nik, $temporaryReason, $receipt, $consentMethod, $consentVersion, $recordedBy) {
            $patient = new Patient($identity);

            if ($nik === null) {
                $patient->identity_status = IdentityStatus::Temporary;
                $patient->temporary_reason = $temporaryReason;
            } else {
                $patient->nik = $nik->value;
                $this->applyLookup($patient, $receipt);
            }

            $patient->save();

            $patient->consents()->create([
                'text_version' => $consentVersion,
                'method' => $consentMethod,
                'recorded_by' => $recordedBy->getKey(),
                'recorded_at' => now(),
            ]);

            return $patient;
        });
    }

    /**
     * Memasang IHS hanya kalau SEMUA syarat terpenuhi: SATUSEHAT menemukan
     * tepat satu rekam IHS, nama tersamarnya cocok dengan nama yang diketik,
     * dan nomor itu belum dipakai pasien lain di klinik ini. Selain itu pasien
     * tetap tersimpan sebagai `ihs_pending` beserta alasannya.
     */
    private function applyLookup(Patient $patient, ?NikLookupReceipt $receipt): void
    {
        if ($receipt !== null) {
            $patient->forceFill(['ihs_checked_at' => $receipt->checkedAt, 'ihs_attempts' => 1]);
        }

        $reason = match (true) {
            $receipt === null => IhsPendingReason::NotChecked,
            $receipt->pendingReason !== null => $receipt->pendingReason,
            ! MaskedName::matches($receipt->maskedName, $patient->name) => IhsPendingReason::NameMismatch,
            Patient::query()->where('ihs_number', $receipt->ihsNumber)->exists() => IhsPendingReason::IhsInUse,
            default => null,
        };

        if ($reason === null) {
            $patient->identity_status = IdentityStatus::Verified;
            $patient->ihs_number = $receipt->ihsNumber;

            return;
        }

        $patient->identity_status = IdentityStatus::IhsPending;
        $patient->forceFill(['ihs_pending_reason' => $reason]);
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return tenant();
    }
}

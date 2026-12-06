<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Exceptions\SatusehatException;
use App\Models\Patient;
use App\Support\Satusehat\SatusehatClient;
use Illuminate\Support\Facades\DB;

/**
 * Mencari ulang nomor IHS pasien `ihs_pending` yang jatuh tempo (S2-08).
 * Berjalan di dalam konteks SATU klinik, dengan kredensial klinik itu.
 *
 * Dua jenis kegagalan dibedakan:
 *  - gangguan di tingkat KLINIK (SATUSEHAT tidak terjangkau / 5xx, jeda
 *    setelah token ditolak, kredensial kosong atau salah) — jalan dihentikan
 *    dan pasien tidak disentuh: jatah percobaan mereka tidak boleh habis
 *    karena SATUSEHAT mati semalam;
 *  - jawaban tentang PASIEN itu (tidak ditemukan, ambigu, permintaan ditolak)
 *    — dihitung sebagai satu percobaan.
 */
final class IhsRetrier
{
    public function __construct(private readonly IhsRetrySchedule $schedule) {}

    public function run(?int $limit = null): IhsRetryReport
    {
        $limit ??= (int) config('satusehat.ihs_retry.per_run');
        $report = new IhsRetryReport;

        $due = $this->schedule->due()->limit($limit)->get();
        if ($due->isEmpty()) {
            return $report;
        }

        try {
            $client = SatusehatClient::forCurrentTenant();
        } catch (SatusehatException $e) {
            return $report->stopped($e);
        }

        $deadline = microtime(true) + (int) config('satusehat.ihs_retry.max_seconds');

        foreach ($due as $patient) {
            // Sisanya menunggu jalan berikutnya; mereka tetap paling depan.
            if (microtime(true) >= $deadline) {
                $report->outOfTime = true;
                break;
            }

            try {
                $report->record($this->attempt($client, $patient));
            } catch (SatusehatException $e) {
                return $report->stopped($e);
            }
        }

        return $report;
    }

    /**
     * Tombol "Cari ulang di SATUSEHAT" di detail pasien: satu pasien, sekarang,
     * dengan profil interaktif (petugas menunggu di layar). Boleh untuk alasan
     * apa pun — termasuk yang perlu ditinjau dan yang jatah otomatisnya habis —
     * karena di sini ada petugas yang memutuskan mencoba lagi.
     *
     * @return IdentityStatus|null status setelahnya; null kalau pasien berubah selama pencarian
     *
     * @throws SatusehatException gangguan tingkat klinik; pasien tidak disentuh
     */
    public function retryOne(Patient $patient): ?IdentityStatus
    {
        return $this->attempt(SatusehatClient::forCurrentTenant()->interactive(), $patient);
    }

    /**
     * Satu pencarian untuk satu pasien.
     *
     * @throws SatusehatException hanya gangguan tingkat klinik
     */
    private function attempt(SatusehatClient $client, Patient $patient): ?IdentityStatus
    {
        $nik = (string) $patient->nik;

        try {
            $found = $client->searchPatientByNik($nik);
            [$ihs, $masked, $failure] = [$found?->ihsNumber, $found?->maskedName, null];
        } catch (SatusehatException $e) {
            if (self::isClinicLevel($e)) {
                throw $e;
            }

            [$ihs, $masked, $failure] = [null, null, IhsPendingReason::fromException($e)];
        }

        return $this->apply($patient->getKey(), $nik, $ihs, $masked, $failure);
    }

    /** Masalahnya di koneksi klinik ke SATUSEHAT, bukan jawaban tentang pasien ini. */
    private static function isClinicLevel(SatusehatException $e): bool
    {
        return $e->reason !== SatusehatException::AMBIGUOUS
            && ($e->isTransient() || in_array($e->reason, [SatusehatException::NOT_CONFIGURED, SatusehatException::INVALID_CREDENTIALS], true));
    }

    /**
     * Menulis hasil dengan baris terkunci, dan hanya kalau pasien masih
     * seperti saat dicari: petugas bisa saja mengamandemen NIK atau
     * memverifikasi pasien itu selama panggilan SATUSEHAT berjalan.
     */
    private function apply(string $patientId, string $nik, ?string $ihs, ?string $masked, ?IhsPendingReason $failure): ?IdentityStatus
    {
        return DB::transaction(function () use ($patientId, $nik, $ihs, $masked, $failure) {
            /** @var Patient|null $patient */
            $patient = Patient::query()->lockForUpdate()->find($patientId);

            if ($patient === null || $patient->identity_status !== IdentityStatus::IhsPending || $patient->nik !== $nik) {
                return null;
            }

            $patient->forceFill(['ihs_checked_at' => now(), 'ihs_attempts' => $patient->ihs_attempts + 1]);
            IhsMatcher::apply($patient, $ihs, $masked, $failure);
            $patient->save();

            return $patient->identity_status;
        });
    }
}

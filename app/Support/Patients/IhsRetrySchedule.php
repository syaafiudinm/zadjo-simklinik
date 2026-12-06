<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Models\Builders\ClinicalBuilder;
use App\Models\Patient;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Kapan pasien `ihs_pending` dicari ulang di SATUSEHAT (S2-08).
 *
 * Tanpa kolom jadwal tersendiri: semuanya diturunkan dari `ihs_attempts`
 * (percobaan ke berapa) dan `ihs_checked_at` (kapan terakhir). Jeda setelah
 * percobaan ke-k = delays[k-1], dan nilai terakhir berlaku seterusnya —
 * bawaannya 1 jam, 6 jam, 24 jam, lalu harian. Karena jedanya tetap, waktu
 * sejak percobaan pertama juga bisa dihitung dari `ihs_attempts`, jadi
 * "berhenti setelah 14 hari" berarti batas jumlah percobaan (bawaan 16).
 *
 * Amandemen NIK mengembalikan `ihs_attempts` ke 0, sehingga pasien itu
 * otomatis mulai lagi dari jadwal pertama.
 */
final class IhsRetrySchedule
{
    /** @var list<int> */
    private readonly array $delays;

    private readonly int $giveUpMinutes;

    public function __construct()
    {
        $this->delays = array_values(array_map('intval', (array) config('satusehat.ihs_retry.delays_minutes')));
        $this->giveUpMinutes = (int) config('satusehat.ihs_retry.give_up_after_days') * 24 * 60;
    }

    /** Alasan yang mungkin selesai dengan sendirinya kalau dicari lagi. */
    public static function isRetryable(?IhsPendingReason $reason): bool
    {
        return $reason === null || ! $reason->needsReview();
    }

    /** Jeda (menit) setelah percobaan ke-$attempt. */
    public function delayAfter(int $attempt): int
    {
        return $this->delays[min(max($attempt, 1), count($this->delays)) - 1];
    }

    /**
     * Percobaan terakhir yang masih dilakukan: percobaan berikutnya sesudahnya
     * akan jatuh lewat batas hari sejak percobaan pertama.
     */
    public function maxAttempts(): int
    {
        $attempt = 1;
        $elapsed = 0;

        while ($elapsed + $this->delayAfter($attempt) <= $this->giveUpMinutes) {
            $elapsed += $this->delayAfter($attempt);
            $attempt++;
        }

        return $attempt;
    }

    public function isExhausted(Patient $patient): bool
    {
        return $patient->ihs_attempts >= $this->maxAttempts();
    }

    /**
     * Kapan pasien ini dicari ulang otomatis; null kalau tidak akan lagi
     * (sudah terverifikasi, perlu ditinjau, atau jatah percobaan habis).
     */
    public function nextAttemptAt(Patient $patient): ?CarbonImmutable
    {
        if ($patient->identity_status !== IdentityStatus::IhsPending
            || ! self::isRetryable($patient->ihs_pending_reason)
            || $this->isExhausted($patient)) {
            return null;
        }

        if ($patient->ihs_attempts === 0 || $patient->ihs_checked_at === null) {
            return CarbonImmutable::now();
        }

        return CarbonImmutable::instance($patient->ihs_checked_at)->addMinutes($this->delayAfter($patient->ihs_attempts));
    }

    /**
     * Pasien yang jatuh tempo dicari ulang, yang paling lama menunggu dulu.
     * Syarat jeda per jumlah percobaan dibangun dari konfigurasi yang sama
     * dengan nextAttemptAt(), jadi SQL dan PHP tidak bisa berbeda pendapat.
     *
     * @return ClinicalBuilder<Patient>
     */
    public function due(?CarbonImmutable $now = null): ClinicalBuilder
    {
        $now ??= CarbonImmutable::now();
        $max = $this->maxAttempts();
        $tail = count($this->delays);

        return Patient::query()
            ->where('identity_status', IdentityStatus::IhsPending)
            ->where(fn ($q) => $q
                ->whereNull('ihs_pending_reason')
                ->orWhereIn('ihs_pending_reason', self::retryableReasons()))
            ->where('ihs_attempts', '<', $max)
            ->where(function (Builder $q) use ($now, $tail) {
                $q->where('ihs_attempts', 0)->orWhereNull('ihs_checked_at');

                // Satu syarat per percobaan dengan jeda khusus, lalu satu
                // syarat untuk semua percobaan yang memakai jeda terakhir.
                for ($attempt = 1; $attempt < $tail; $attempt++) {
                    $q->orWhere(fn ($q) => $q
                        ->where('ihs_attempts', $attempt)
                        ->where('ihs_checked_at', '<=', $now->subMinutes($this->delayAfter($attempt))));
                }

                $q->orWhere(fn ($q) => $q
                    ->where('ihs_attempts', '>=', $tail)
                    ->where('ihs_checked_at', '<=', $now->subMinutes($this->delayAfter($tail))));
            })
            ->orderByRaw('ihs_checked_at IS NOT NULL')
            ->orderBy('ihs_checked_at');
    }

    /**
     * Daftar "perlu tindakan": tertunda dengan alasan yang butuh petugas, atau
     * yang pencarian otomatisnya sudah berhenti.
     *
     * @param  ClinicalBuilder<Patient>  $query
     */
    public function applyNeedsAction(ClinicalBuilder $query): void
    {
        $query->where('identity_status', IdentityStatus::IhsPending)
            ->where(fn ($q) => $q
                ->whereIn('ihs_pending_reason', self::reviewReasons())
                ->orWhere('ihs_attempts', '>=', $this->maxAttempts()));
    }

    /** @return list<string> */
    private static function retryableReasons(): array
    {
        return array_values(array_map(
            fn (IhsPendingReason $r) => $r->value,
            array_filter(IhsPendingReason::cases(), fn (IhsPendingReason $r) => ! $r->needsReview()),
        ));
    }

    /** @return list<string> */
    private static function reviewReasons(): array
    {
        return array_values(array_map(
            fn (IhsPendingReason $r) => $r->value,
            array_filter(IhsPendingReason::cases(), fn (IhsPendingReason $r) => $r->needsReview()),
        ));
    }
}

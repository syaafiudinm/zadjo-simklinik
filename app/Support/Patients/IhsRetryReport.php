<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Enums\IdentityStatus;
use App\Exceptions\SatusehatException;

/** Ringkasan satu jalan pencarian ulang IHS di satu klinik, untuk log dan perintah artisan. */
final class IhsRetryReport
{
    public int $verified = 0;

    public int $stillPending = 0;

    /** Berubah oleh petugas selama pencarian berjalan; dibiarkan. */
    public int $skipped = 0;

    public ?string $stoppedBecause = null;

    public bool $outOfTime = false;

    public function record(?IdentityStatus $result): void
    {
        match ($result) {
            IdentityStatus::Verified => $this->verified++,
            null => $this->skipped++,
            default => $this->stillPending++,
        };
    }

    public function stopped(SatusehatException $e): self
    {
        $this->stoppedBecause = $e->reason;

        return $this;
    }

    public function attempted(): int
    {
        return $this->verified + $this->stillPending;
    }

    /** @return array{verified: int, still_pending: int, skipped: int, stopped_because: string|null, out_of_time: bool} */
    public function toArray(): array
    {
        return [
            'verified' => $this->verified,
            'still_pending' => $this->stillPending,
            'skipped' => $this->skipped,
            'stopped_because' => $this->stoppedBecause,
            'out_of_time' => $this->outOfTime,
        ];
    }
}

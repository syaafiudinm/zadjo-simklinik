<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Support\Patients\IhsRetrier;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Log;

/**
 * Pencarian ulang IHS untuk SATU klinik (S2-08). Di-dispatch tiap jam oleh
 * `satusehat:retry-ihs`, satu job per klinik aktif yang punya kredensial.
 *
 * TenantAwareJob menjamin job ini berjalan di database dan dengan kredensial
 * klinik pemiliknya, apa pun konteks terakhir worker. Tidak di-retry: jalan
 * berikutnya satu jam lagi, dan pasien yang belum tersentuh tetap paling depan.
 */
class RetryPendingIhs extends TenantAwareJob implements ShouldBeUnique
{
    public int $tries = 1;

    /** Satu jalan per klinik dalam satu waktu; kunci lepas saat job selesai. */
    public int $uniqueFor = 3600;

    public function uniqueId(): string
    {
        return $this->tenantId ?? (string) tenant()?->getTenantKey();
    }

    public function handleForTenant(IhsRetrier $retrier): void
    {
        $report = $retrier->run();

        if ($report->attempted() > 0 || $report->stoppedBecause !== null) {
            Log::info('Pencarian ulang IHS', ['tenant' => $this->tenantId, ...$report->toArray()]);
        }
    }
}

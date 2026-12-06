<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\TenantStatus;
use App\Jobs\RetryPendingIhs;
use App\Models\Tenant;
use App\Support\Patients\IhsRetrier;
use Illuminate\Console\Command;

/**
 * Scheduler → satu job RetryPendingIhs per klinik aktif yang punya kredensial
 * SATUSEHAT (S2-08). Klinik yang hanya-baca atau ditangguhkan dilewati: job
 * ini menulis ke data pasien.
 *
 * `--tenant=<slug> --sync` menjalankannya langsung untuk satu klinik — untuk
 * uji manual, tanpa worker.
 */
class RetryPendingIhsCommand extends Command
{
    protected $signature = 'satusehat:retry-ihs
        {--tenant= : Hanya klinik dengan slug ini}
        {--sync : Jalankan langsung di proses ini, bukan lewat antrian}';

    protected $description = 'Mencari ulang nomor IHS pasien yang tertunda, satu job per klinik.';

    public function handle(): int
    {
        $tenants = Tenant::query()
            ->where('status', TenantStatus::Active->value)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))
            ->get()
            ->filter(fn (Tenant $tenant) => $tenant->satusehatCredential() !== null);

        if ($tenants->isEmpty()) {
            $this->components->info('Tidak ada klinik aktif dengan kredensial SATUSEHAT.');

            return self::SUCCESS;
        }

        foreach ($tenants as $tenant) {
            if ($this->option('sync')) {
                $report = $tenant->run(fn () => app(IhsRetrier::class)->run());
                $this->components->twoColumnDetail($tenant->slug, sprintf(
                    '%d terverifikasi, %d masih tertunda%s',
                    $report->verified,
                    $report->stillPending,
                    $report->stoppedBecause !== null ? ", berhenti: {$report->stoppedBecause}" : '',
                ));

                continue;
            }

            // Closure berblok: PendingDispatch men-dispatch saat dihancurkan,
            // dan harus terjadi selagi masih di dalam konteks klinik.
            $tenant->run(function () {
                RetryPendingIhs::dispatch();
            });
            $this->components->twoColumnDetail($tenant->slug, 'dijadwalkan');
        }

        return self::SUCCESS;
    }
}

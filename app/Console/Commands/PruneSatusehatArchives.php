<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\TenantStatus;
use App\Models\SatusehatPayloadArchive;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * Memangkas arsip payload SATUSEHAT yang melewati masa retensi (PRD §5.3),
 * di setiap database klinik, sebagai user MySQL runtime klinik itu.
 *
 * Satu klinik yang gagal tidak menghentikan klinik lain: pemangkasan bukan
 * migrasi — tertinggal sehari tidak merusak apa pun.
 */
class PruneSatusehatArchives extends Command
{
    protected $signature = 'satusehat:prune-archives {--days= : Retensi dalam hari (bawaan: satusehat.archive_retention_days)}';

    protected $description = 'Menghapus arsip payload SATUSEHAT yang lebih tua dari masa retensi, di semua klinik.';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('satusehat.archive_retention_days'));

        if ($days < 1) {
            $this->components->error('Retensi minimal 1 hari.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $failed = 0;

        Tenant::query()->where('status', '!=', TenantStatus::Provisioning->value)->each(function (Tenant $tenant) use ($cutoff, &$failed) {
            try {
                $deleted = $tenant->run(fn () => SatusehatPayloadArchive::where('occurred_at', '<', $cutoff)->delete());
                $this->components->twoColumnDetail($tenant->slug, "{$deleted} arsip dihapus");
            } catch (Throwable $e) {
                $failed++;
                $this->components->error("{$tenant->slug}: {$e->getMessage()}");
            }
        });

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

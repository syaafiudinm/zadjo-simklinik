<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Enums\TenantStatus;
use App\Enums\VendorActivity;
use App\Models\Tenant;
use App\Models\VendorUser;
use App\Support\Audit\VendorActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jalur resmi mengubah status klinik: aktif, hanya-baca, ditangguhkan.
 *
 * Perubahan berlaku pada request klinik berikutnya — tenant di-resolve ulang
 * dari database pusat di setiap request (tanpa cache resolver), dan
 * EnsureTenantIsUsable membaca statusnya dari sana.
 */
final class TenantStatusChanger
{
    public function __construct(private readonly VendorActivityLogger $activity) {}

    public function change(Tenant $tenant, TenantStatus $to, string $reason, ?VendorUser $actor = null): Tenant
    {
        return DB::connection(config('tenancy.database.central_connection'))->transaction(function () use ($tenant, $to, $reason, $actor) {
            // Dibaca ulang dengan kunci baris: status yang tampil di layar
            // operator bisa sudah basi — misalnya provisioning yang baru
            // selesai, atau operator lain yang mengubahnya lebih dulu.
            /** @var Tenant $locked */
            $locked = Tenant::whereKey($tenant->getTenantKey())->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (! $from->canTransitionTo($to)) {
                throw ValidationException::withMessages([
                    'status' => $from === $to
                        ? "Klinik ini sudah berstatus {$to->label()}."
                        : "Status {$from->label()} tidak dapat diubah ke {$to->label()}.",
                ]);
            }

            $locked->status = $to;
            $locked->save();

            $this->activity->record(VendorActivity::TenantStatusChanged, $locked, [
                'from' => $from->value,
                'to' => $to->value,
                'reason' => $reason,
            ], $actor);

            return $locked;
        });
    }
}

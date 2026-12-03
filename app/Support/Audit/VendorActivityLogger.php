<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\VendorActivity;
use App\Models\Tenant;
use App\Models\VendorActivityLog;
use App\Models\VendorUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * Satu-satunya jalan menulis jejak aktivitas vendor.
 *
 * Pasangan AuditLogger untuk konteks pusat. Modelnya memakai koneksi pusat,
 * jadi aman dipanggil dari dalam konteks tenant sekalipun — misalnya listener
 * yang berjalan di tengah provisioning.
 */
final class VendorActivityLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function record(
        VendorActivity $event,
        ?Tenant $tenant = null,
        array $context = [],
        ?VendorUser $actor = null,
    ): VendorActivityLog {
        $actor ??= $this->currentActor();
        // Sama dengan AuditLogger: hanya request yang benar-benar dicocokkan
        // rute yang punya IP dan user agent bermakna.
        $http = request()->route() !== null;

        return VendorActivityLog::create([
            'occurred_at' => now(),
            'event' => $event,
            'vendor_user_id' => $actor?->id,
            'actor_label' => $actor?->label(),
            'tenant_id' => $tenant?->getTenantKey(),
            'tenant_label' => $tenant ? "{$tenant->name} ({$tenant->slug})" : null,
            'context' => $context === [] ? null : $context,
            'ip_address' => $http ? request()->ip() : null,
            'user_agent' => $http ? Str::limit((string) request()->userAgent(), 509) : null,
            'request_id' => Context::get('request_id'),
        ]);
    }

    private function currentActor(): ?VendorUser
    {
        $user = Auth::guard('vendor')->user();

        return $user instanceof VendorUser ? $user : null;
    }
}

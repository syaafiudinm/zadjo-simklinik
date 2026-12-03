<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\VendorActivity;
use App\Models\VendorUser;
use App\Support\Audit\VendorActivityLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Events\Dispatcher;

/**
 * Pasangan AuditSecurityEvents untuk guard `vendor`: event autentikasi panel
 * vendor dicatat ke `vendor_activity_logs` di database pusat.
 *
 * Penyaringannya lewat nama guard, bukan status tenancy. Event milik guard
 * `web` (staf klinik) tidak pernah masuk ke sini, dan event guard `vendor`
 * tidak pernah masuk ke jejak audit klinik.
 */
class RecordVendorAuthActivity
{
    public function __construct(private readonly VendorActivityLogger $activity) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, [$this, 'login']);
        $events->listen(Logout::class, [$this, 'logout']);
        $events->listen(Failed::class, [$this, 'failed']);
        $events->listen(Lockout::class, [$this, 'lockout']);
    }

    public function login(Login $event): void
    {
        if ($event->guard === 'vendor' && $event->user instanceof VendorUser) {
            $this->activity->record(VendorActivity::Login, actor: $event->user);
        }
    }

    public function logout(Logout $event): void
    {
        if ($event->guard === 'vendor' && $event->user instanceof VendorUser) {
            $this->activity->record(VendorActivity::Logout, context: [
                'reason' => request()->attributes->get('logout_reason', 'manual'),
            ], actor: $event->user);
        }
    }

    public function failed(Failed $event): void
    {
        if ($event->guard === 'vendor') {
            $this->activity->record(VendorActivity::LoginFailed, context: [
                'email' => $event->credentials['email'] ?? null,
            ]);
        }
    }

    public function lockout(Lockout $event): void
    {
        // Event Lockout tidak membawa nama guard; yang membedakan adalah rute
        // yang memicunya.
        if ($event->request->routeIs('vendor.*')) {
            $this->activity->record(VendorActivity::Lockout, context: [
                'email' => $event->request->input('email'),
            ]);
        }
    }
}

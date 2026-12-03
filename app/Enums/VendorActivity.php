<?php

declare(strict_types=1);

namespace App\Enums;

/** Jenis kejadian di jejak aktivitas vendor (`vendor_activity_logs`). */
enum VendorActivity: string
{
    case Login = 'login';
    case LoginFailed = 'login_failed';
    case Lockout = 'lockout';
    case Logout = 'logout';
    case TenantRegistered = 'tenant_registered';
    case TenantStatusChanged = 'tenant_status_changed';

    public function label(): string
    {
        return match ($this) {
            self::Login => 'Masuk',
            self::LoginFailed => 'Gagal masuk',
            self::Lockout => 'Login dikunci sementara',
            self::Logout => 'Keluar',
            self::TenantRegistered => 'Klinik didaftarkan',
            self::TenantStatusChanged => 'Status klinik diubah',
        };
    }
}

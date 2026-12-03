<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\VendorUser;
use Illuminate\Database\Seeder;

/**
 * Seeder database PUSAT.
 *
 * Untuk isi database tenant, lihat TenantDatabaseSeeder — dijalankan per tenant
 * oleh `php artisan tenants:seed`.
 */
class DatabaseSeeder extends Seeder
{
    /** Akun operator panel vendor untuk lokal. HANYA untuk lingkungan lokal. */
    public const LOCAL_VENDOR_EMAIL = 'operator@simklinik.test';

    public function run(): void
    {
        if (app()->environment('local')) {
            VendorUser::updateOrCreate(
                ['email' => self::LOCAL_VENDOR_EMAIL],
                ['name' => 'Operator Lokal', 'password' => TenantSeeder::LOCAL_PASSWORD],
            );

            $this->command?->info('  Panel vendor: '.self::LOCAL_VENDOR_EMAIL.' / '.TenantSeeder::LOCAL_PASSWORD);
        }

        $this->call(TenantSeeder::class);
        $this->call(LocalSatusehatCredentialSeeder::class);
    }
}

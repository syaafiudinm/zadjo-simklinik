<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\SatusehatEnvironment;
use App\Models\Tenant;
use App\Support\Satusehat\SatusehatTokenProvider;
use Illuminate\Database\Seeder;

/**
 * Mengisi kredensial SATUSEHAT sandbox ke Klinik Melati dari `.env` lokal
 * (`SATUSEHAT_LOCAL_*`), supaya tidak perlu diketik ulang setiap `make fresh`.
 *
 * Hanya di APP_ENV=local, hanya environment staging, hanya satu klinik
 * contoh. Idempoten: dijalankan ulang memperbarui kredensial yang ada.
 * Kredensial runtime tetap dibaca dari database, bukan dari .env.
 */
class LocalSatusehatCredentialSeeder extends Seeder
{
    public const TENANT_SLUG = 'klinik-melati';

    public function run(SatusehatTokenProvider $tokens): void
    {
        if (! app()->environment('local')) {
            return;
        }

        $values = array_map(
            fn ($value) => is_string($value) ? trim($value) : '',
            (array) config('satusehat.local_credentials'),
        );

        if (in_array('', $values, true)) {
            $this->command?->line('  SATUSEHAT: SATUSEHAT_LOCAL_* kosong — isi kredensial lewat Pengaturan → SATUSEHAT.');

            return;
        }

        $tenant = Tenant::where('slug', self::TENANT_SLUG)->first();

        if ($tenant === null) {
            return;
        }

        $credential = $tenant->satusehatCredentials()->firstOrNew(['environment' => SatusehatEnvironment::Staging]);

        // Token milik kredensial lama dibuang sebelum kunci cachenya berubah.
        if ($credential->exists) {
            $tokens->reset($credential);
        }

        $credential->fill($values);

        if ($credential->isDirty()) {
            $credential->verified_at = null;
            $credential->last_error = null;
            $credential->save();
        }

        $mode = config('satusehat.fake') ? ' (SATUSEHAT_FAKE=true — masih memakai tiruan)' : '';
        $this->command?->info('  SATUSEHAT sandbox: kredensial Klinik Melati terisi'.$mode);
    }
}

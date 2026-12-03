<?php

declare(strict_types=1);

namespace App\Support\Satusehat;

use App\Exceptions\SatusehatException;
use App\Models\SatusehatCredential;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Access token OAuth2 SATUSEHAT per klinik per environment (FR-M0.2).
 *
 * KUNCI CACHE MEMUAT ID TENANT SECARA EKSPLISIT, dan store-nya diambil lewat
 * Cache::store() — sengaja TIDAK bergantung pada tag tenant dari
 * CacheTenancyBootstrapper. Tag itu hanya berlaku untuk pemanggilan lewat
 * facade di dalam konteks tenant (ARCHITECTURE §11); token yang diminta dari
 * konteks pusat atau dari kode yang memakai store() langsung akan berbagi
 * kunci. Token klinik A yang terpakai untuk klinik B berarti data pasien A
 * terkirim atas nama organisasi B — risiko kritis PRD §12.
 *
 * Kunci juga memuat sidik client_id: token lama tidak pernah terpakai lagi
 * setelah kredensial diganti, walaupun forget() terlewat.
 */
final class SatusehatTokenProvider
{
    public function token(SatusehatCredential $credential): string
    {
        $cache = $this->cache();
        $key = self::cacheKey($credential);

        if (($token = $this->cachedToken($key)) !== null) {
            return $token;
        }

        $this->throwIfBackingOff($credential);

        // Satu permintaan token per kredensial pada satu waktu. Tanpa kunci,
        // sepuluh job yang mulai bersamaan meminta sepuluh token — SATUSEHAT
        // memblokir permintaan token yang terlalu sering.
        return $cache->lock($key.':lock', 15)->block(10, function () use ($cache, $key, $credential) {
            if (($token = $this->cachedToken($key)) !== null) {
                return $token;
            }

            $this->throwIfBackingOff($credential);

            [$token, $ttl] = $this->request($credential);

            // Waktu kedaluwarsa disimpan di dalam nilai dan diperiksa sendiri,
            // bukan hanya dipercayakan ke TTL Redis: TTL Redis berjalan dengan
            // jam Redis, keputusan "masih berlaku" mengikuti jam aplikasi.
            $cache->put($key, ['token' => $token, 'expires_at' => now()->getTimestamp() + $ttl], $ttl);

            return $token;
        });
    }

    /** Membuang token tersimpan — setelah kredensial diganti, atau saat SATUSEHAT menjawab 401. */
    public function forget(SatusehatCredential $credential): void
    {
        $this->cache()->forget(self::cacheKey($credential));
    }

    /** Membuang juga penanda kegagalan — dipakai setelah kredensial diganti operator. */
    public function reset(SatusehatCredential $credential): void
    {
        $this->forget($credential);
        $this->cache()->forget(self::failureKey($credential));
    }

    public static function cacheKey(SatusehatCredential $credential): string
    {
        return sprintf(
            'satusehat:token:%s:%s:%s',
            $credential->tenant_id,
            $credential->environment->value,
            substr(hash('sha256', $credential->client_id), 0, 16),
        );
    }

    public static function failureKey(SatusehatCredential $credential): string
    {
        return self::cacheKey($credential).':failed-until';
    }

    /**
     * @return array{0: string, 1: int} token dan umur cache dalam detik
     */
    private function request(SatusehatCredential $credential): array
    {
        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout((int) config('satusehat.profiles.background.connect_timeout'))
                ->timeout((int) config('satusehat.profiles.background.timeout'))
                ->post($credential->environment->oauthUrl().'/accesstoken?grant_type=client_credentials', [
                    'client_id' => $credential->client_id,
                    'client_secret' => $credential->client_secret,
                ]);
        } catch (ConnectionException $e) {
            throw SatusehatException::unreachable($e);
        }

        $token = $response->json('access_token');

        if ($response->successful() && is_string($token) && $token !== '') {
            // Dokumentasi mencontohkan expires_in sebagai string ("3599").
            $lifetime = (int) $response->json('expires_in', 3599);
            $ttl = max(60, $lifetime - (int) config('satusehat.token.expiry_margin_seconds'));

            return [$token, $ttl];
        }

        $detail = OperationOutcome::detail($response);

        if ($response->serverError()) {
            throw SatusehatException::unavailable($response->status(), $detail);
        }

        // 4xx pada permintaan token: kredensial ditolak. SATUSEHAT hanya
        // mengizinkan satu percobaan lagi per menit, jadi tandai.
        $this->cache()->put(
            self::failureKey($credential),
            now()->addSeconds((int) config('satusehat.token.failure_backoff_seconds'))->getTimestamp(),
            (int) config('satusehat.token.failure_backoff_seconds'),
        );

        throw SatusehatException::invalidCredentials($detail);
    }

    private function cachedToken(string $key): ?string
    {
        $cached = $this->cache()->get($key);

        return is_array($cached) && is_string($cached['token'] ?? null) && (int) ($cached['expires_at'] ?? 0) > now()->getTimestamp()
            ? $cached['token']
            : null;
    }

    private function throwIfBackingOff(SatusehatCredential $credential): void
    {
        // Redis mengembalikan angka sebagai string — tanpa cast, jeda ini
        // tidak pernah berlaku dan setiap retry memperpanjang blokir SATUSEHAT.
        $until = (int) $this->cache()->get(self::failureKey($credential), 0);

        if ($until > now()->getTimestamp()) {
            throw SatusehatException::backingOff($until - now()->getTimestamp());
        }
    }

    private function cache(): Repository
    {
        return Cache::store();
    }
}

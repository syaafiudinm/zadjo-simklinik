<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * FR-M21.6 — logout otomatis setelah idle, dapat diatur per klinik.
 *
 * Tidak mengandalkan SESSION_LIFETIME. Umur sesi di store bersifat global
 * untuk seluruh aplikasi dan perilakunya bergantung driver; batas idle di sini
 * dibaca per tenant dan ditegakkan dengan cap waktu di dalam sesi, sehingga
 * bisa diuji dan tidak berubah kalau driver sesi diganti.
 *
 * Penegakan di server hanya berbunyi pada request berikutnya. Supaya layar
 * berisi data pasien tidak tetap terbuka di meja yang ditinggal, frontend
 * juga menghitung idle dari aktivitas pengguna dan logout sendiri (lihat
 * resources/js/Lib/useIdleLogout.ts).
 *
 * Dipakai juga oleh panel vendor sebagai `EnforceIdleTimeout:vendor`, dengan
 * batas dari `simklinik.vendor.idle_timeout_minutes`.
 */
class EnforceIdleTimeout
{
    public const SESSION_KEY = 'last_activity_at';

    /**
     * Ditandai oleh polling (layar antrian S2-07, dst.). Request seperti ini
     * tetap ditolak kalau sesi sudah idle, tapi TIDAK dihitung sebagai
     * aktivitas — kalau dihitung, layar yang ditinggal terbuka di meja
     * perawat tidak akan pernah logout dari sisi server.
     */
    public const PASSIVE_HEADER = 'X-Passive-Refresh';

    public function handle(Request $request, Closure $next, string $guard = 'web'): Response
    {
        if (! $request->user($guard)) {
            return $next($request);
        }

        $limit = self::limitMinutes($guard) * 60;
        $last = $request->session()->get(self::SESSION_KEY);

        if (is_int($last) && now()->getTimestamp() - $last > $limit) {
            $request->attributes->set('logout_reason', 'idle_server');
            Auth::guard($guard)->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()
                ->route($guard === 'vendor' ? 'vendor.login' : 'login')
                ->with('status', self::expiredMessage($guard));
        }

        if (! $request->headers->has(self::PASSIVE_HEADER)) {
            self::touch($request);
        }

        return $next($request);
    }

    public static function touch(Request $request): void
    {
        $request->session()->put(self::SESSION_KEY, now()->getTimestamp());
    }

    public static function limitMinutes(string $guard = 'web'): int
    {
        if ($guard === 'vendor') {
            return (int) config('simklinik.vendor.idle_timeout_minutes');
        }

        return tenant() instanceof Tenant
            ? tenant()->idleTimeoutMinutes()
            : (int) config('simklinik.idle_timeout_minutes');
    }

    public static function expiredMessage(string $guard = 'web'): string
    {
        $minutes = self::limitMinutes($guard);

        return "Sesi berakhir karena tidak ada aktivitas selama {$minutes} menit. Silakan masuk kembali.";
    }
}

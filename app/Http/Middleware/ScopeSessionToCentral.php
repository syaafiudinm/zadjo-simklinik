<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pasangan ScopeSessionToTenant untuk panel vendor dan Horizon.
 *
 * Sesi yang terbit di sini ditandai milik pusat lewat kunci yang SAMA dengan
 * yang dipakai ScopeSessionToTenant (`_tenant_id`), dengan nilai `central`.
 * Akibatnya pengikatan berlaku dua arah tanpa mengubah middleware tenant:
 *
 * - cookie panel vendor yang dibawa ke subdomain klinik bertemu pemilik
 *   `central` ≠ id klinik, dan dibakar oleh ScopeSessionToTenant;
 * - cookie klinik yang dibawa ke panel vendor bertemu pemilik berupa id
 *   klinik, dan dibakar di sini.
 *
 * Cookie sesi sudah terikat host, jadi di browser yang wajar ini tidak pernah
 * terjadi — yang memicunya adalah cookie yang dipindah tangan.
 */
class ScopeSessionToCentral
{
    public const OWNER = 'central';

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $owner = $session->get(ScopeSessionToTenant::TENANT_KEY);

        if ($owner !== null && $owner !== self::OWNER) {
            Log::warning('Sesi milik klinik ditolak di panel vendor dan dibatalkan.', [
                'session_tenant' => $owner,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            $session->invalidate();
        }

        $session->put(ScopeSessionToTenant::TENANT_KEY, self::OWNER);

        return $next($request);
    }
}

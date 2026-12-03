<?php

declare(strict_types=1);

namespace App\Http\Controllers\Vendor\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Requests\Vendor\VendorLoginRequest;
use App\Models\VendorUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Vendor/Login');
    }

    public function store(VendorLoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        // Cegah session fixation. Penanda pemilik sesi (`central`) dari
        // ScopeSessionToCentral ikut terbawa karena regenerate() mempertahankan isi sesi.
        $request->session()->regenerate();
        EnforceIdleTimeout::touch($request);

        /** @var VendorUser $user */
        $user = $request->user('vendor');
        $user->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('vendor.tenants.index'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $idle = $request->input('reason') === 'idle';
        $request->attributes->set('logout_reason', $idle ? 'idle_client' : 'manual');
        Auth::guard('vendor')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $redirect = redirect()->route('vendor.login');

        return $idle ? $redirect->with('status', EnforceIdleTimeout::expiredMessage('vendor')) : $redirect;
    }
}

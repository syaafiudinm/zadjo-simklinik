<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Models\VendorUser;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var Tenant|null $tenant */
        $tenant = tenant();

        return [
            ...parent::share($request),

            'appName' => config('app.name'),

            'auth' => fn () => $this->auth($request),

            // `null` di konteks pusat. Frontend memakai ini untuk membedakan
            // landing page vendor dari aplikasi klinik, dan untuk memunculkan
            // banner hanya-baca tanpa perlu tiap halaman mengirimkannya sendiri.
            'tenant' => $tenant instanceof Tenant ? [
                'slug' => $tenant->slug,
                'name' => $tenant->name,
                'status' => $tenant->status->value,
                'statusLabel' => $tenant->status->label(),
                'readOnly' => $tenant->isReadOnly(),
                'idleTimeoutMinutes' => $tenant->idleTimeoutMinutes(),
            ] : null,

            // Operator panel vendor. `null` di dalam klinik: guard vendor tidak
            // pernah di-resolve di subdomain tenant.
            'vendor' => fn () => $this->vendor($request),

            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }

    /**
     * Permission dikirim ke frontend HANYA untuk menyembunyikan menu. Setiap
     * aksi tetap diperiksa ulang di server; menyembunyikan tombol bukan
     * otorisasi.
     *
     * @return array<string, mixed>
     */
    private function auth(Request $request): array
    {
        // Pengguna klinik hanya ada di database klinik. Di konteks pusat guard
        // `web` tidak boleh di-resolve sama sekali: cookie klinik yang dibawa
        // ke host pusat akan membuatnya mencari tabel `users` di database
        // pusat — tabel yang tidak ada dan tidak boleh ada di sana.
        $user = tenancy()->initialized ? $request->user() : null;

        if (! $user instanceof User) {
            return ['user' => null, 'permissions' => [], 'roles' => []];
        }

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values(),
            'roles' => $user->getRoleNames()->map(fn (string $role) => [
                'name' => $role,
                'label' => PermissionCatalog::roleLabel($role),
            ])->values(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function vendor(Request $request): ?array
    {
        if (tenancy()->initialized) {
            return null;
        }

        $user = $request->user('vendor');

        if (! $user instanceof VendorUser) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'idleTimeoutMinutes' => (int) config('simklinik.vendor.idle_timeout_minutes'),
        ];
    }
}

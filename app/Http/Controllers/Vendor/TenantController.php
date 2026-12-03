<?php

declare(strict_types=1);

namespace App\Http\Controllers\Vendor;

use App\Enums\TenantStatus;
use App\Enums\VendorActivity;
use App\Exceptions\TenantProvisioningException;
use App\Http\Controllers\Controller;
use App\Jobs\ProvisionTenant;
use App\Models\Tenant;
use App\Models\VendorActivityLog;
use App\Models\VendorUser;
use App\Services\Tenancy\TenantProvisioner;
use App\Services\Tenancy\TenantStatusChanger;
use App\Support\Audit\VendorActivityLogger;
use App\Support\Tenancy\TenantRegistrationRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel vendor — registry klinik (S1-10).
 *
 * Semua yang dibaca di sini berasal dari database PUSAT: metadata tenant dan
 * jejak aktivitas vendor. Koneksi pusat login sebagai user MySQL yang tidak
 * punya hak atas database klinik mana pun, jadi controller ini secara
 * struktural tidak bisa membaca rekam medis (PRD §4.2) — bukan sekadar tidak
 * melakukannya.
 */
class TenantController extends Controller
{
    /** Slug yang provisioningnya dimulai dari sesi ini dan belum terlihat hasilnya. */
    private const WATCH_KEY = 'vendor.provisioning_watch';

    public function index(Request $request): Response
    {
        $tenants = Tenant::query()->latest()->get();

        return Inertia::render('Vendor/Tenants/Index', [
            'tenants' => $tenants->map(fn (Tenant $tenant) => $this->summary($tenant, $request))->values(),
            'provisioningFailures' => $this->collectProvisioningFailures($request),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Vendor/Tenants/Create', [
            'centralDomain' => config('tenancy.primary_central_domain'),
            'defaultPlan' => 'pratama',
        ]);
    }

    public function store(Request $request, TenantProvisioner $provisioner, VendorActivityLogger $activity): RedirectResponse
    {
        $input = $request->validate(TenantRegistrationRules::rules(), TenantRegistrationRules::messages());

        $tenant = $provisioner->register(
            $input['slug'],
            $input['name'],
            $input['admin_email'],
            ($input['admin_name'] ?? '') !== '' ? $input['admin_name'] : null,
            ($input['plan'] ?? '') !== '' ? $input['plan'] : 'pratama',
        );

        $activity->record(VendorActivity::TenantRegistered, $tenant, [
            'admin_email' => $tenant->admin_email,
            'plan' => $tenant->plan,
        ], $this->operator($request));

        $request->session()->push(self::WATCH_KEY, $tenant->slug);

        try {
            // Di produksi job ini berjalan di worker antrian `provisioning`.
            // Dengan driver `sync` (test, atau lokal tanpa worker) ia berjalan
            // di request ini dan kegagalannya terlempar langsung ke sini.
            ProvisionTenant::dispatch($tenant->id);
        } catch (TenantProvisioningException $e) {
            Cache::forget(TenantProvisioner::failureCacheKey($tenant->slug));
            $this->forgetWatched($request, $tenant->slug);

            return back()->withInput()->with('error', $e->getMessage().' Semua yang sempat dibuat sudah dibersihkan.');
        }

        return redirect()
            ->route('vendor.tenants.show', $tenant->slug)
            ->with('success', "Klinik {$tenant->name} didaftarkan. Undangan dikirim ke {$tenant->admin_email} setelah database siap.");
    }

    public function show(Request $request, Tenant $tenant): Response
    {
        return Inertia::render('Vendor/Tenants/Show', [
            'clinic' => [
                ...$this->summary($tenant, $request),
                'databaseName' => $tenant->db_name,
                'databaseHost' => $tenant->db_host ? $tenant->db_host.':'.$tenant->db_port : null,
                'provisioningStep' => $tenant->status === TenantStatus::Provisioning
                    ? (TenantProvisioner::STEPS[$tenant->provisioning_step] ?? null)
                    : null,
            ],
            'statusOptions' => collect(TenantStatus::manual())->map(fn (TenantStatus $status) => [
                'value' => $status->value,
                'label' => $status->label(),
                'description' => $status->description(),
            ])->values(),
            'activity' => VendorActivityLog::query()
                ->where('tenant_id', $tenant->getTenantKey())
                ->latest('occurred_at')
                ->limit(50)
                ->get()
                ->map(fn (VendorActivityLog $log) => [
                    'id' => $log->id,
                    'occurredAt' => $log->occurred_at->toIso8601String(),
                    'event' => $log->event->value,
                    'eventLabel' => $log->event->label(),
                    'actor' => $log->actor_label,
                    'context' => $log->context,
                ]),
        ]);
    }

    public function updateStatus(Request $request, Tenant $tenant, TenantStatusChanger $changer): RedirectResponse
    {
        $input = $request->validate([
            'status' => ['required', Rule::in(array_map(fn (TenantStatus $s) => $s->value, TenantStatus::manual()))],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'reason.required' => 'Tuliskan alasan perubahan status.',
            'reason.min' => 'Alasan minimal :min karakter, supaya jejaknya bermakna saat ditelusuri.',
        ]);

        $updated = $changer->change($tenant, TenantStatus::from($input['status']), $input['reason'], $this->operator($request));

        return back()->with('success', "Status {$updated->name} kini {$updated->status->label()}.");
    }

    /** @return array<string, mixed> */
    private function summary(Tenant $tenant, Request $request): array
    {
        $port = $request->getPort();
        $default = $request->isSecure() ? 443 : 80;

        return [
            'id' => $tenant->id,
            'slug' => $tenant->slug,
            'name' => $tenant->name,
            'status' => $tenant->status->value,
            'statusLabel' => $tenant->status->label(),
            'plan' => $tenant->plan,
            'url' => $request->getScheme().'://'.$tenant->primaryDomain().($port === $default ? '' : ':'.$port),
            'createdAt' => $tenant->created_at?->toIso8601String(),
            'activatedAt' => $tenant->activated_at?->toIso8601String(),
        ];
    }

    /**
     * Provisioning yang gagal menghapus baris tenantnya sendiri (tidak ada
     * klinik setengah jadi), jadi pesan kegagalannya hanya tersisa di cache
     * selama 10 menit. Slug yang didaftarkan dari sesi ini diperiksa di sini
     * supaya operator tahu klinik yang baru ia buat tidak sekadar "hilang".
     *
     * @return list<array{slug: string, step: string|null, message: string}>
     */
    private function collectProvisioningFailures(Request $request): array
    {
        $failures = [];

        foreach ((array) $request->session()->get(self::WATCH_KEY, []) as $slug) {
            $tenant = Tenant::where('slug', $slug)->first();

            if ($tenant?->status === TenantStatus::Provisioning) {
                continue;
            }

            $this->forgetWatched($request, $slug);

            if ($tenant !== null) {
                continue;
            }

            $failure = Cache::pull(TenantProvisioner::failureCacheKey($slug));
            $failures[] = [
                'slug' => $slug,
                'step' => isset($failure['step']) ? (TenantProvisioner::STEPS[$failure['step']] ?? $failure['step']) : null,
                'message' => $failure['message'] ?? 'Provisioning gagal. Lihat log worker untuk penyebabnya.',
            ];
        }

        return $failures;
    }

    private function forgetWatched(Request $request, string $slug): void
    {
        $request->session()->put(self::WATCH_KEY, array_values(array_diff(
            (array) $request->session()->get(self::WATCH_KEY, []),
            [$slug],
        )));
    }

    private function operator(Request $request): ?VendorUser
    {
        $user = $request->user('vendor');

        return $user instanceof VendorUser ? $user : null;
    }
}

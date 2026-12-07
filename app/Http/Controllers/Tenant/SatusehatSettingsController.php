<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Models\SatusehatCredential;
use App\Models\Tenant;
use App\Support\Audit\AuditLogger;
use App\Support\Satusehat\SatusehatConnectionTester;
use App\Support\Satusehat\SatusehatTokenProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pengaturan → SATUSEHAT (FR-M0.1, FR-M0.3 langkah 1).
 *
 * Kredensial selalu dibaca lewat tenant yang sedang aktif — tidak ada id
 * kredensial di URL atau form yang bisa diganti untuk menyentuh milik klinik lain.
 * Client Secret tidak pernah dikirim balik ke browser.
 */
class SatusehatSettingsController extends Controller
{
    public function show(): Response
    {
        Gate::authorize('satusehat.view');

        $tenant = $this->tenant();
        $credential = $tenant->satusehatCredential();
        $environment = $tenant->satusehatEnvironment();

        return Inertia::render('Settings/Satusehat', [
            'environment' => ['value' => $environment->value, 'label' => $environment->label()],
            // Supaya "Terhubung" dari SATUSEHAT tiruan tidak disangka koneksi sungguhan.
            'fakeMode' => (bool) config('satusehat.fake'),
            'credential' => $credential ? [
                'organizationId' => $credential->organization_id,
                'clientIdMasked' => $credential->maskedClientId(),
                'verifiedAt' => $credential->verified_at?->toIso8601String(),
                'lastCheckedAt' => $credential->last_checked_at?->toIso8601String(),
                'lastError' => $credential->last_error,
            ] : null,
        ]);
    }

    public function update(Request $request, SatusehatTokenProvider $tokens, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('satusehat.update');

        $tenant = $this->tenant();
        $credential = $tenant->satusehatCredential();
        $isNew = $credential === null;

        $input = $request->validate([
            'organization_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'client_id' => [$isNew ? 'required' : 'nullable', 'string', 'max:255'],
            'client_secret' => [$isNew ? 'required' : 'nullable', 'string', 'max:255'],
        ], [
            'organization_id.regex' => 'Organization ID hanya berisi huruf, angka, dan tanda hubung.',
            'client_id.required' => 'Client ID wajib diisi.',
            'client_secret.required' => 'Client Secret wajib diisi.',
        ]);

        $credential ??= $tenant->satusehatCredentials()->make(['environment' => $tenant->satusehatEnvironment()]);

        // Token dan penanda kegagalan milik kredensial LAMA dibuang sebelum
        // kunci cachenya ikut berubah bersama client_id.
        if (! $isNew) {
            $tokens->reset($credential);
        }

        $credential->organization_id = trim($input['organization_id']);
        if (filled($input['client_id'] ?? null)) {
            $credential->client_id = trim($input['client_id']);
        }
        if (filled($input['client_secret'] ?? null)) {
            $credential->client_secret = trim($input['client_secret']);
        }

        $changed = array_keys($credential->getDirty());

        if ($changed === []) {
            return back()->with('status', 'Tidak ada perubahan.');
        }

        // Kredensial yang berubah belum terbukti; uji ulang dibutuhkan.
        $credential->verified_at = null;
        $credential->last_error = null;
        $credential->save();

        $values = array_intersect_key($credential->getAttributes(), array_flip(array_intersect($changed, ['organization_id', 'client_id', 'client_secret'])));
        // Log audit dibaca admin klinik dan tidak bisa dihapus: Client ID
        // dicatat tersamar seperti di layar pengaturan — cukup untuk mengenali
        // kredensial mana yang dipasang (S2-10). Secret disamarkan AuditLogger.
        if (array_key_exists('client_id', $values)) {
            $values['client_id'] = $credential->maskedClientId();
        }
        $audit->record(
            $isNew ? AuditEvent::Created : AuditEvent::Updated,
            $credential,
            new: $values,
            context: ['environment' => $credential->environment->value],
        );

        return back()->with('success', 'Kredensial SATUSEHAT tersimpan. Tekan "Uji koneksi" untuk memastikannya.');
    }

    public function test(SatusehatConnectionTester $tester): RedirectResponse
    {
        Gate::authorize('satusehat.update');

        $credential = $this->tenant()->satusehatCredential();

        if (! $credential instanceof SatusehatCredential) {
            return back()->with('error', 'Isi dan simpan kredensial SATUSEHAT lebih dulu.');
        }

        $result = $tester->test($credential);

        return back()->with($result->ok ? 'success' : 'error', $result->message);
    }

    private function tenant(): Tenant
    {
        /** @var Tenant */
        return tenant();
    }
}

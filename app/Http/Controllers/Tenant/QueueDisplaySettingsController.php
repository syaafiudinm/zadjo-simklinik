<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Polyclinic;
use App\Models\QueueDisplay;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pengaturan → Display ruang tunggu (S2-09). Admin klinik membuat token
 * untuk setiap TV dan mencabutnya kalau TV hilang/diganti. Token utuh hanya
 * tampil sekali, tepat setelah dibuat.
 */
class QueueDisplaySettingsController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('clinic_setting.view');

        $polyclinics = Polyclinic::query()->orderBy('name')->get(['id', 'name', 'is_active']);
        $names = $polyclinics->pluck('name', 'id');
        $users = User::query()->pluck('name', 'id');

        return Inertia::render('Settings/Displays', [
            'displays' => QueueDisplay::query()->orderByRaw('revoked_at IS NOT NULL')->orderByDesc('id')->get()
                ->map(fn (QueueDisplay $d) => [
                    'id' => $d->id,
                    'name' => $d->name,
                    'polyclinics' => $d->polyclinic_ids === null
                        ? null
                        : collect($d->polyclinic_ids)->map(fn ($id) => $names[$id] ?? "#{$id}")->values()->all(),
                    'createdBy' => $users[$d->getAttribute('created_by')] ?? null,
                    'createdAt' => $d->created_at?->toIso8601String(),
                    'lastSeenAt' => $d->last_seen_at?->toIso8601String(),
                    'revokedAt' => $d->revoked_at?->toIso8601String(),
                ]),
            'polyclinics' => $polyclinics->where('is_active', true)->map(fn (Polyclinic $p) => ['id' => $p->id, 'name' => $p->name])->values(),
            // Diisi sekali setelah store(): URL lengkap berisi token.
            'issuedUrl' => $request->session()->get('issuedDisplayUrl'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('clinic_setting.update');

        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'polyclinic_ids' => ['nullable', 'array'],
            'polyclinic_ids.*' => ['integer', Rule::exists('polyclinics', 'id')],
        ], [
            'name.required' => 'Beri nama display, misalnya "TV Ruang Tunggu".',
        ]);

        $ids = array_values(array_unique(array_map('intval', $input['polyclinic_ids'] ?? [])));

        [$display, $token] = QueueDisplay::issue($input['name'], $ids === [] ? null : $ids, $request->user());

        return redirect()->route('settings.displays')
            ->with('success', "Display \"{$display->name}\" dibuat. Salin alamatnya sekarang — alamat ini tidak bisa ditampilkan lagi.")
            ->with('issuedDisplayUrl', route('display.show', ['token' => $token]));
    }

    public function revoke(Request $request, QueueDisplay $display): RedirectResponse
    {
        Gate::authorize('clinic_setting.update');

        if (! $display->isRevoked()) {
            $display->revoke($request->user());
        }

        return back()->with('success', "Display \"{$display->name}\" dicabut. Layar itu berhenti menampilkan antrian dalam 2 detik.");
    }
}

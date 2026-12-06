<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Enums\QueueStatus;
use App\Http\Controllers\Controller;
use App\Models\Polyclinic;
use App\Models\QueueDisplay;
use App\Models\QueueEntry;
use App\Support\Queue\QueueTicketIssuer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Display ruang tunggu (S2-09, FR-M2.3, FR-M2.4) — dibuka tanpa login staf.
 *
 * Layar ini dilihat semua orang di ruang tunggu (UU PDP), jadi yang dikirim
 * ke browser hanya kode nomor dan nama poli: tanpa nama pasien, tanpa nomor
 * RM, tanpa jenis prioritas (ibu hamil, disabilitas juga informasi
 * kesehatan). Daftar ini sengaja dibangun field per field, bukan dari model.
 */
class WaitingRoomDisplayController extends Controller
{
    /** Panggilan sejauh ini ke belakang masih diumumkan oleh display yang baru tersambung lagi. */
    private const ANNOUNCE_WINDOW_SECONDS = 120;

    private const NEXT_LIMIT = 4;

    public function show(Request $request, string $token, QueueTicketIssuer $issuer): Response
    {
        $display = QueueDisplay::findByToken($token);

        if ($display === null) {
            // Token tidak dikenal di klinik ini, atau sudah dicabut. Tidak
            // dibedakan: keduanya berarti layar ini tidak boleh menampilkan apa pun.
            return Inertia::render('Display/Unavailable')->toResponse($request)->setStatusCode(404);
        }

        $display->markSeen();

        return Inertia::render('Display/Show', [
            'clinic' => (string) tenant('name'),
            'display' => $display->name,
            'board' => fn () => $this->board($display, $issuer->clinicDate()),
        ])->toResponse($request);
    }

    /** @return array{polyclinics: list<array<string, mixed>>, announcements: list<array<string, mixed>>} */
    private function board(QueueDisplay $display, string $date): array
    {
        $polyclinics = Polyclinic::query()
            ->where('is_active', true)
            ->when($display->polyclinic_ids !== null, fn ($q) => $q->whereIn('id', $display->polyclinic_ids))
            ->orderBy('name')
            ->get(['id', 'name']);

        $entries = QueueEntry::query()
            ->where('queue_date', $date)
            ->whereIn('polyclinic_id', $polyclinics->pluck('id'))
            ->whereIn('status', [QueueStatus::Waiting, QueueStatus::Called, QueueStatus::Serving])
            ->inCallOrder()
            ->get(['id', 'polyclinic_id', 'display_code', 'status', 'priority', 'number', 'called_at', 'call_count'])
            ->groupBy('polyclinic_id');

        $announcements = [];

        $board = $polyclinics->map(function (Polyclinic $poli) use ($entries, &$announcements) {
            /** @var Collection<int, QueueEntry> $mine */
            $mine = $entries->get($poli->id, collect());

            $current = $mine->whereIn('status', [QueueStatus::Called, QueueStatus::Serving])->sortByDesc('called_at')->first();

            foreach ($mine->where('status', QueueStatus::Called) as $called) {
                if ($called->called_at !== null && $called->called_at->gt(now()->subSeconds(self::ANNOUNCE_WINDOW_SECONDS))) {
                    $announcements[] = [
                        // Berubah setiap panggil ulang, jadi panggil ulang ikut diumumkan.
                        'key' => $called->id.':'.$called->call_count,
                        'displayCode' => $called->display_code,
                        'polyclinic' => $poli->name,
                        'calledAt' => $called->called_at->toIso8601String(),
                    ];
                }
            }

            return [
                'id' => $poli->id,
                'name' => $poli->name,
                'current' => $current === null ? null : [
                    'displayCode' => $current->display_code,
                    'status' => $current->status->value,
                ],
                'next' => $mine->where('status', QueueStatus::Waiting)->take(self::NEXT_LIMIT)->pluck('display_code')->values()->all(),
            ];
        })->values()->all();

        usort($announcements, fn ($a, $b) => strcmp($a['calledAt'], $b['calledAt']));

        return ['polyclinics' => $board, 'announcements' => $announcements];
    }
}

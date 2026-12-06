<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Enums\QueuePriority;
use App\Enums\QueueStatus;
use App\Exceptions\InvalidQueueTransitionException;
use App\Exceptions\QueueTicketException;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\Polyclinic;
use App\Models\QueueEntry;
use App\Support\Queue\QueueCaller;
use App\Support\Queue\QueueTicketIssuer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Antrian: mengambil nomor dari Pendaftaran (S2-06) dan layar petugas per
 * poli — panggil, panggil ulang, layani, selesai, tidak hadir, batal (S2-07).
 *
 * Semua perubahan status lewat QueueEntry/QueueCaller yang mengunci baris;
 * controller hanya menerjemahkan penolakan menjadi pesan untuk petugas.
 */
class QueueEntryController extends Controller
{
    /** Riwayat selesai/batal hari ini yang ditampilkan di layar petugas. */
    private const FINISHED_LIMIT = 30;

    public function index(Request $request, QueueTicketIssuer $issuer): Response
    {
        Gate::authorize('queue.view');

        $date = $issuer->clinicDate();
        $polyclinics = $this->polyclinics($date);

        $selectedId = (int) $request->query('polyclinic');
        $selected = $polyclinics->firstWhere('id', $selectedId) ?? $polyclinics->first();

        return Inertia::render('Queue/Index', [
            'queueDate' => $date,
            'polyclinics' => $polyclinics->values(),
            'selectedPolyclinicId' => $selected['id'] ?? null,
            'queue' => $selected === null ? null : $this->board((int) $selected['id'], $date),
            'priorities' => collect(QueuePriority::cases())
                ->map(fn (QueuePriority $p) => ['value' => $p->value, 'label' => $p->label()])
                ->values(),
        ]);
    }

    public function callNext(Request $request, Polyclinic $polyclinic, QueueCaller $caller): RedirectResponse
    {
        Gate::authorize('queue.update');

        try {
            $entry = $caller->callNext($polyclinic, $request->user());
        } catch (InvalidQueueTransitionException $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($entry === null) {
            return back()->with('error', "Tidak ada pasien yang menunggu di {$polyclinic->name}.");
        }

        return back()->with('success', "Memanggil {$entry->display_code} — {$entry->patient?->name}.");
    }

    public function transition(Request $request, QueueEntry $queueEntry): RedirectResponse
    {
        Gate::authorize('queue.update');

        // "Dipanggil" hanya lewat panggil-berikutnya: di sana urutan prioritas
        // dan kunci per poli berlaku. Tidak ada jalan pintas memanggil nomor
        // tertentu yang melompati pasien gawat darurat.
        $input = $request->validate([
            'to' => ['required', Rule::enum(QueueStatus::class)->except([QueueStatus::Called])],
        ]);

        $to = QueueStatus::from($input['to']);

        return $this->attempt(
            fn () => $queueEntry->transitionTo($to, $request->user()),
            "{$queueEntry->display_code}: {$to->label()}.",
        );
    }

    public function recall(Request $request, QueueEntry $queueEntry): RedirectResponse
    {
        Gate::authorize('queue.update');

        return $this->attempt(
            fn () => $queueEntry->recall($request->user()),
            "Memanggil ulang {$queueEntry->display_code}.",
        );
    }

    public function updatePriority(Request $request, QueueEntry $queueEntry): RedirectResponse
    {
        Gate::authorize('queue.update');

        $input = $request->validate(['priority' => ['required', Rule::enum(QueuePriority::class)]]);
        $priority = QueuePriority::from($input['priority']);

        return $this->attempt(
            fn () => $queueEntry->changePriority($priority),
            "Prioritas {$queueEntry->display_code}: {$priority->label()}.",
        );
    }

    public function store(Request $request, QueueTicketIssuer $issuer): RedirectResponse
    {
        Gate::authorize('queue.create');

        $input = $request->validate([
            // Rule `exists` memakai koneksi default — database klinik yang
            // sedang aktif — jadi id pasien klinik lain tidak pernah lolos.
            'patient_id' => ['required', 'uuid', Rule::exists('patients', 'id')],
            'polyclinic_id' => ['required', 'integer', Rule::exists('polyclinics', 'id')],
            'priority' => ['required', Rule::enum(QueuePriority::class)],
        ], [
            'patient_id.exists' => 'Pasien tidak ditemukan di klinik ini.',
            'polyclinic_id.required' => 'Pilih poli tujuan.',
            'polyclinic_id.exists' => 'Poli tidak ditemukan.',
        ]);

        $patient = Patient::query()->findOrFail($input['patient_id']);
        $polyclinic = Polyclinic::query()->findOrFail($input['polyclinic_id']);

        try {
            $entry = $issuer->issue($patient, $polyclinic, QueuePriority::from($input['priority']));
        } catch (QueueTicketException $e) {
            throw ValidationException::withMessages(['polyclinic_id' => $e->getMessage()]);
        }

        return back()
            ->with('success', "Nomor antrian {$entry->display_code} — {$polyclinic->name}.")
            ->with('issuedTicket', self::ticket($entry, $patient, $polyclinic));
    }

    /** @return array<string, mixed> */
    public static function ticket(QueueEntry $entry, Patient $patient, Polyclinic $polyclinic): array
    {
        return [
            'id' => $entry->id,
            'displayCode' => $entry->display_code,
            'queueDate' => $entry->queue_date->toDateString(),
            'issuedAt' => $entry->created_at?->toIso8601String(),
            'polyclinic' => $polyclinic->name,
            'priority' => $entry->priority === QueuePriority::None ? null : $entry->priority->label(),
            // Perkiraan kasar: nomor lebih kecil yang masih menunggu. Pasien
            // berprioritas bisa menyalip; estimasi waktu (FR-M2.6) menyusul.
            'waitingAhead' => QueueEntry::query()
                ->where('queue_date', $entry->queue_date->toDateString())
                ->where('polyclinic_id', $polyclinic->getKey())
                ->whereIn('status', [QueueStatus::Waiting, QueueStatus::Called])
                ->where('number', '<', $entry->number)
                ->count(),
            'patient' => ['id' => $patient->id, 'name' => $patient->name, 'medicalRecordNumber' => $patient->medical_record_number],
        ];
    }

    private function attempt(callable $change, string $success): RedirectResponse
    {
        try {
            $change();
        } catch (InvalidQueueTransitionException $e) {
            // Biasanya petugas lain lebih dulu menekan tombol di layar yang
            // belum diperbarui polling. Pesan menjelaskan keadaan terbaru.
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $success);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function polyclinics(string $date): Collection
    {
        $counts = QueueEntry::query()
            ->where('queue_date', $date)
            ->whereIn('status', QueueStatus::active())
            ->selectRaw('polyclinic_id, status, count(*) as total')
            ->groupBy('polyclinic_id', 'status')
            ->get()
            ->groupBy('polyclinic_id');

        return Polyclinic::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function (Polyclinic $p) use ($counts) {
                $rows = $counts->get($p->id, collect());

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'waiting' => (int) $rows->where('status', QueueStatus::Waiting)->sum('total'),
                    'inProgress' => (int) $rows->whereIn('status', [QueueStatus::Called, QueueStatus::Serving])->sum('total'),
                ];
            });
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function board(int $polyclinicId, string $date): array
    {
        $base = fn () => QueueEntry::query()
            ->with(['patient:id,name,medical_record_number,birth_date,sex', 'handler:id,name'])
            ->where('queue_date', $date)
            ->where('polyclinic_id', $polyclinicId);

        $present = fn (Collection $entries) => $entries->map(fn (QueueEntry $e) => $this->entry($e))->values()->all();

        return [
            'inProgress' => $present($base()->whereIn('status', [QueueStatus::Called, QueueStatus::Serving])->orderBy('called_at')->get()),
            'waiting' => $present($base()->where('status', QueueStatus::Waiting)->inCallOrder()->get()),
            'finished' => $present($base()
                ->whereIn('status', [QueueStatus::Done, QueueStatus::NoShow, QueueStatus::Cancelled])
                ->orderByDesc('finished_at')
                ->limit(self::FINISHED_LIMIT)
                ->get()),
        ];
    }

    /** @return array<string, mixed> */
    private function entry(QueueEntry $e): array
    {
        return [
            'id' => $e->id,
            'displayCode' => $e->display_code,
            'status' => ['value' => $e->status->value, 'label' => $e->status->label()],
            'priority' => ['value' => $e->priority->value, 'label' => $e->priority->label()],
            'allowedTransitions' => array_map(fn (QueueStatus $s) => $s->value, $e->status->allowedTransitions()),
            'issuedAt' => $e->created_at?->toIso8601String(),
            'calledAt' => $e->called_at?->toIso8601String(),
            'callCount' => $e->call_count,
            'servingAt' => $e->serving_at?->toIso8601String(),
            'finishedAt' => $e->finished_at?->toIso8601String(),
            'handledBy' => $e->handler?->name,
            'patient' => $e->patient === null ? null : [
                'id' => $e->patient->id,
                'name' => $e->patient->name,
                'medicalRecordNumber' => $e->patient->medical_record_number,
                'age' => $e->patient->birth_date?->age,
                'sex' => $e->patient->sex?->label(),
            ],
        ];
    }
}

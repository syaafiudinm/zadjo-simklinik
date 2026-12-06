<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Enums\QueuePriority;
use App\Enums\QueueStatus;
use App\Exceptions\QueueTicketException;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\Polyclinic;
use App\Models\QueueEntry;
use App\Support\Queue\QueueTicketIssuer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mengambil nomor antrian dari halaman Pendaftaran (S2-06). Layar petugas
 * antrian — panggil, layani, selesai — menyusul di S2-07.
 */
class QueueEntryController extends Controller
{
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
}

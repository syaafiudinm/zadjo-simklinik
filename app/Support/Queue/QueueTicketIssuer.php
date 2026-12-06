<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Enums\QueuePriority;
use App\Enums\QueueStatus;
use App\Exceptions\QueueTicketException;
use App\Models\Patient;
use App\Models\Polyclinic;
use App\Models\QueueEntry;
use App\Models\Tenant;
use App\Support\Sequence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Menerbitkan nomor antrian (FR-M2.1, FR-M2.2).
 *
 * Nomor dari App\Support\Sequence, penghitung per poli per TANGGAL KLINIK:
 * `queue:<poli>:<YYYY-MM-DD>`. Satu pernyataan atomik, aman lintas proses
 * (keputusan #31) — bukan MAX(number)+1, dan bukan lockForUpdate pada baris
 * penghitung yang mungkin belum ada. Nomor "reset" setiap hari karena hari
 * baru berarti nama penghitung baru; tidak ada job tengah malam yang bisa lupa
 * berjalan.
 */
final class QueueTicketIssuer
{
    public function __construct(private readonly Sequence $sequence) {}

    /**
     * @throws QueueTicketException
     */
    public function issue(Patient $patient, Polyclinic $polyclinic, QueuePriority $priority = QueuePriority::None, ?CarbonImmutable $at = null): QueueEntry
    {
        if (! $polyclinic->is_active) {
            throw QueueTicketException::inactivePolyclinic($polyclinic);
        }

        $date = $this->clinicDate($at);

        return DB::transaction(function () use ($patient, $polyclinic, $priority, $date) {
            // Mengunci baris pasien menyerialkan penerbitan untuk pasien yang
            // sama: klik ganda di tombol "Ambil nomor" tidak menghasilkan dua
            // nomor. Pasien lain tidak ikut menunggu.
            Patient::query()->lockForUpdate()->findOrFail($patient->getKey());

            $existing = QueueEntry::query()
                ->where('patient_id', $patient->getKey())
                ->where('polyclinic_id', $polyclinic->getKey())
                ->where('queue_date', $date)
                ->whereIn('status', QueueStatus::active())
                ->first();

            if ($existing !== null) {
                throw QueueTicketException::alreadyQueued($existing, $polyclinic);
            }

            $number = $this->sequence->next("queue:{$polyclinic->getKey()}:{$date}");

            return QueueEntry::create([
                'queue_date' => $date,
                'polyclinic_id' => $polyclinic->getKey(),
                'number' => $number,
                'display_code' => QueueEntry::displayCode($polyclinic->queue_prefix, $number),
                'patient_id' => $patient->getKey(),
                'priority' => $priority,
            ]);
        });
    }

    /** Tanggal "hari ini" menurut jam dinding klinik (ARCHITECTURE §7.6). */
    public function clinicDate(?CarbonImmutable $at = null): string
    {
        /** @var Tenant $tenant */
        $tenant = tenant();

        return ($at ?? CarbonImmutable::now())->setTimezone($tenant->timezone())->toDateString();
    }
}

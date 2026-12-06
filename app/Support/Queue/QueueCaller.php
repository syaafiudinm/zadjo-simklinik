<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Enums\QueueStatus;
use App\Models\Polyclinic;
use App\Models\QueueEntry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/**
 * "Panggil berikutnya" (S2-07).
 *
 * Dua petugas di poli yang sama tidak boleh memanggil pasien yang sama. Baris
 * POLI dikunci sebagai mutex: pemanggil kedua menunggu sampai pemanggil
 * pertama commit, lalu memilih dari keadaan terbaru.
 *
 * Sengaja bukan `FOR UPDATE SKIP LOCKED` pada baris antrian: urutan panggil
 * memakai ORDER BY CASE (filesort), dan InnoDB mengunci SEMUA baris yang
 * dipindai, bukan hanya yang dikembalikan — pemanggil kedua akan melewati
 * semuanya dan keliru melihat antrian kosong.
 */
final class QueueCaller
{
    public function __construct(private readonly QueueTicketIssuer $issuer) {}

    /** Antrian yang dipanggil, atau null kalau tidak ada yang menunggu. */
    public function callNext(Polyclinic $polyclinic, ?Authenticatable $by = null): ?QueueEntry
    {
        $date = $this->issuer->clinicDate();

        return DB::transaction(function () use ($polyclinic, $by, $date) {
            Polyclinic::query()->lockForUpdate()->findOrFail($polyclinic->getKey());

            // Kunci baris kandidat menjaga balapan lain: petugas lain sedang
            // membatalkan pasien teratas. Kita menunggu commit-nya, lalu
            // InnoDB membaca versi terbaru dan pasien itu tersaring keluar —
            // bukan dipilih dari snapshot lama lalu gagal saat ditransisikan.
            $next = QueueEntry::query()
                ->where('queue_date', $date)
                ->where('polyclinic_id', $polyclinic->getKey())
                ->where('status', QueueStatus::Waiting)
                ->inCallOrder()
                ->lockForUpdate()
                ->first();

            return $next?->transitionTo(QueueStatus::Called, $by);
        });
    }
}

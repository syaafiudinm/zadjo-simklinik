<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\QueuePriority;
use App\Enums\QueueStatus;
use App\Exceptions\InvalidQueueTransitionException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Satu nomor antrian (M2). Dibuat hanya lewat QueueTicketIssuer, supaya
 * nomor selalu berasal dari penghitung atomik.
 *
 * Status hanya berubah lewat transitionTo(): aturannya di QueueStatus, dan
 * barisnya dikunci selama perubahan, supaya dua petugas yang menekan tombol
 * bersamaan tidak bisa sama-sama "memanggil" pasien yang sama (S2-07).
 *
 * @property string $id
 * @property \Carbon\Carbon $queue_date
 * @property int $polyclinic_id
 * @property int $number
 * @property string $display_code
 * @property string $patient_id
 * @property QueuePriority $priority
 * @property QueueStatus $status
 * @property \Carbon\Carbon|null $called_at
 * @property int $call_count
 * @property \Carbon\Carbon|null $serving_at
 * @property \Carbon\Carbon|null $finished_at
 * @property int|null $handled_by
 */
class QueueEntry extends ClinicalModel
{
    use HasUuids;

    protected $fillable = ['queue_date', 'polyclinic_id', 'number', 'display_code', 'patient_id', 'priority'];

    protected $attributes = [
        'status' => 'waiting',
        'priority' => 'none',
        'call_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'queue_date' => 'date',
            'priority' => QueuePriority::class,
            'status' => QueueStatus::class,
            'called_at' => 'datetime',
            'serving_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** "A-007". Nomor di atas 999 tetap utuh: "A-1000". */
    public static function displayCode(string $prefix, int $number): string
    {
        return $prefix.'-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Memindahkan status dengan baris terkunci. Status dibaca ulang di dalam
     * kunci — keputusan diambil dari keadaan database, bukan dari salinan
     * model yang mungkin sudah basi di tangan pemanggil.
     *
     * @throws InvalidQueueTransitionException
     */
    public function transitionTo(QueueStatus $to, ?Authenticatable $by = null): self
    {
        return $this->mutateLocked(function (self $locked) use ($to, $by) {
            if (! $locked->status->canTransitionTo($to)) {
                throw InvalidQueueTransitionException::between($locked->display_code, $locked->status, $to);
            }

            $now = now();
            $locked->status = $to;

            match ($to) {
                QueueStatus::Called => $locked->forceFill(['called_at' => $now, 'call_count' => $locked->call_count + 1]),
                QueueStatus::Serving => $locked->forceFill(['serving_at' => $now]),
                QueueStatus::Done, QueueStatus::Cancelled, QueueStatus::NoShow => $locked->forceFill(['finished_at' => $now]),
                // Kembali menunggu setelah tidak hadir: tanda selesai dibuang,
                // jejak panggilan sebelumnya tetap ada di call_count dan audit.
                QueueStatus::Waiting => $locked->forceFill(['finished_at' => null]),
            };

            if ($by !== null && in_array($to, [QueueStatus::Called, QueueStatus::Serving, QueueStatus::Done], true)) {
                $locked->handled_by = $by->getAuthIdentifier();
            }
        });
    }

    /**
     * Panggil ulang (pasien belum datang ke ruang periksa). Bukan transisi
     * status — tetap "dipanggil" — tetapi cap waktu panggilan diperbarui,
     * supaya display ruang tunggu (S2-09) mengumumkannya lagi.
     *
     * @throws InvalidQueueTransitionException
     */
    public function recall(?Authenticatable $by = null): self
    {
        return $this->mutateLocked(function (self $locked) use ($by) {
            if ($locked->status !== QueueStatus::Called) {
                throw InvalidQueueTransitionException::recall($locked->display_code, $locked->status);
            }

            $locked->forceFill(['called_at' => now(), 'call_count' => $locked->call_count + 1]);
            if ($by !== null) {
                $locked->handled_by = $by->getAuthIdentifier();
            }
        });
    }

    /**
     * Mengubah prioritas (FR-M2.7). Hanya selama masih menunggu: setelah
     * dipanggil, prioritas tidak lagi menentukan apa pun. Perubahannya
     * tercatat di jejak audit lewat Auditable (nilai lama → baru, oleh siapa).
     *
     * @throws InvalidQueueTransitionException
     */
    public function changePriority(QueuePriority $priority): self
    {
        return $this->mutateLocked(function (self $locked) use ($priority) {
            if ($locked->status !== QueueStatus::Waiting) {
                throw InvalidQueueTransitionException::priorityLocked($locked->display_code, $locked->status);
            }

            $locked->priority = $priority;
        });
    }

    /**
     * Urutan panggil (keputusan S2-07): prioritas mutlak menurut
     * QueuePriority::rank(), lalu nomor. CASE dibangun dari enum supaya urutan
     * di SQL tidak pernah menyimpang dari rank().
     *
     * @param  \Illuminate\Database\Eloquent\Builder<self>  $query
     */
    public function scopeInCallOrder($query): void
    {
        $cases = collect(QueuePriority::cases())
            ->map(fn (QueuePriority $p) => "WHEN '{$p->value}' THEN {$p->rank()}")
            ->implode(' ');

        $query->orderByRaw("CASE priority {$cases} ELSE 9 END")->orderBy('number');
    }

    /**
     * @param  callable(self): void  $change
     */
    private function mutateLocked(callable $change): self
    {
        $fresh = DB::transaction(function () use ($change) {
            /** @var self $locked */
            $locked = static::query()->lockForUpdate()->findOrFail($this->getKey());
            $change($locked);
            $locked->save();

            return $locked;
        });

        $this->setRawAttributes($fresh->getAttributes(), sync: true);

        return $this;
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /**
     * Petugas terakhir yang memanggil / melayani / menyelesaikan.
     *
     * @return BelongsTo<User, $this>
     */
    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    /** @return BelongsTo<Polyclinic, $this> */
    public function polyclinic(): BelongsTo
    {
        return $this->belongsTo(Polyclinic::class);
    }

    /** Label audit tanpa nama pasien (keputusan #9). */
    public function auditLabel(): string
    {
        return 'Antrian '.$this->display_code.' '.$this->queue_date?->toDateString();
    }
}

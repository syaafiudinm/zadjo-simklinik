<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Polyclinic;
use App\Models\QueueEntry;
use RuntimeException;

/** Nomor antrian tidak bisa diterbitkan, dengan alasan yang bisa ditindaklanjuti petugas. */
class QueueTicketException extends RuntimeException
{
    public function __construct(string $message, public readonly ?QueueEntry $existing = null)
    {
        parent::__construct($message);
    }

    public static function inactivePolyclinic(Polyclinic $polyclinic): self
    {
        return new self("{$polyclinic->name} sedang tidak aktif dan tidak menerima antrian.");
    }

    public static function alreadyQueued(QueueEntry $existing, Polyclinic $polyclinic): self
    {
        return new self(
            "Pasien ini sudah memegang nomor {$existing->display_code} di {$polyclinic->name} hari ini ({$existing->status->label()}).",
            $existing,
        );
    }
}

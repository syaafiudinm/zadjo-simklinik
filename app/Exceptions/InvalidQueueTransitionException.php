<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\QueueStatus;
use DomainException;

/** Perpindahan status antrian yang tidak diizinkan QueueStatus (FR-M2.5). */
class InvalidQueueTransitionException extends DomainException
{
    public static function between(string $displayCode, QueueStatus $from, QueueStatus $to): self
    {
        return new self("Antrian {$displayCode} berstatus {$from->label()} dan tidak dapat diubah menjadi {$to->label()}.");
    }
}

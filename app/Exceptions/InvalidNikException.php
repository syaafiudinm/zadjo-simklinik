<?php

declare(strict_types=1);

namespace App\Exceptions;

use InvalidArgumentException;

/** Struktur NIK tidak valid. Pesannya ditampilkan apa adanya ke petugas. */
class InvalidNikException extends InvalidArgumentException {}

<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Penghitung bernama yang aman dipakai bersamaan, di database klinik yang
 * sedang aktif.
 *
 * Satu pernyataan atomik, bukan `SELECT MAX(...) + 1`: dua petugas yang
 * menyimpan pada milidetik yang sama mendapat nomor berbeda, karena MySQL
 * mengunci baris penghitung selama INSERT … ON DUPLICATE KEY UPDATE.
 * `LAST_INSERT_ID(expr)` menyimpan hasilnya per koneksi, jadi pembacaan
 * sesudahnya tidak tertukar dengan sesi lain.
 */
final class Sequence
{
    public function next(string $name): int
    {
        if (! tenancy()->initialized) {
            throw new LogicException("Penghitung [{$name}] hanya ada di database klinik.");
        }

        $connection = DB::connection();
        $connection->statement(
            'INSERT INTO sequences (name, value, updated_at) VALUES (?, LAST_INSERT_ID(1), NOW())
             ON DUPLICATE KEY UPDATE value = LAST_INSERT_ID(value + 1), updated_at = NOW()',
            [$name],
        );

        return (int) $connection->selectOne('SELECT LAST_INSERT_ID() AS value')->value;
    }
}

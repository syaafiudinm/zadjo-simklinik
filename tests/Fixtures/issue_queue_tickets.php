<?php

/*
 * Dijalankan sebagai PROSES TERPISAH oleh QueueTest untuk membuktikan
 * penomoran antrian aman saat banyak petugas mengambil nomor bersamaan.
 * Environment (database test, prefix) diwarisi dari proses PHPUnit.
 *
 * Argumen: <tenant-id> <polyclinic-id> <patient-id>... Satu nomor per pasien;
 * mencetak satu kode tampilan per baris.
 */

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenant = App\Models\Tenant::findOrFail($argv[1]);

$tenant->run(function () use ($argv) {
    $issuer = app(App\Support\Queue\QueueTicketIssuer::class);
    $polyclinic = App\Models\Polyclinic::findOrFail((int) $argv[2]);

    foreach (array_slice($argv, 3) as $patientId) {
        echo $issuer->issue(App\Models\Patient::findOrFail($patientId), $polyclinic)->display_code, PHP_EOL;
    }
});

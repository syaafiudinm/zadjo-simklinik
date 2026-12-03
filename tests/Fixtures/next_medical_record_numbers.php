<?php

/*
 * Dijalankan sebagai PROSES TERPISAH oleh PatientTest untuk membuktikan
 * penomoran rekam medis aman saat banyak petugas menyimpan bersamaan.
 * Environment (database test, prefix) diwarisi dari proses PHPUnit.
 *
 * Argumen: <tenant-id> <jumlah>. Mencetak satu nomor per baris.
 */

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenant = App\Models\Tenant::findOrFail($argv[1]);

$tenant->run(function () use ($argv) {
    $generator = app(App\Support\Patients\MedicalRecordNumberGenerator::class);

    for ($i = 0; $i < (int) $argv[2]; $i++) {
        echo $generator->next(), PHP_EOL;
    }
});

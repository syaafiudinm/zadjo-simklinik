<?php

/*
 * Dijalankan sebagai PROSES TERPISAH oleh QueueTest untuk membuktikan dua
 * petugas di poli yang sama tidak bisa memanggil pasien yang sama (S2-07).
 * Environment (database test, prefix) diwarisi dari proses PHPUnit.
 *
 * Argumen: <tenant-id> <polyclinic-id> <jumlah-panggilan>. Mencetak satu kode
 * tampilan per panggilan, atau "-" kalau tidak ada yang menunggu.
 */

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenant = App\Models\Tenant::findOrFail($argv[1]);

$tenant->run(function () use ($argv) {
    $caller = app(App\Support\Queue\QueueCaller::class);
    $polyclinic = App\Models\Polyclinic::findOrFail((int) $argv[2]);

    for ($i = 0; $i < (int) $argv[3]; $i++) {
        echo $caller->callNext($polyclinic)?->display_code ?? '-', PHP_EOL;
    }
});

<?php

/*
 * Dijalankan sebagai PROSES TERPISAH oleh QueueTest: meniru petugas yang
 * sedang membatalkan sebuah antrian — baris terkunci, belum commit — tepat
 * ketika petugas lain menekan "Panggil berikutnya".
 *
 * Argumen: <tenant-id> <queue-entry-id> <tahan-milidetik>. Mencetak "locked"
 * setelah baris terkunci, lalu membatalkan dan commit.
 */

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$tenant = App\Models\Tenant::findOrFail($argv[1]);

$tenant->run(function () use ($argv) {
    Illuminate\Support\Facades\DB::transaction(function () use ($argv) {
        $entry = App\Models\QueueEntry::query()->lockForUpdate()->findOrFail($argv[2]);
        echo 'locked', PHP_EOL;
        flush();
        usleep((int) $argv[3] * 1000);
        $entry->transitionTo(App\Enums\QueueStatus::Cancelled);
    });
});

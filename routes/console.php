<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Retensi arsip payload SATUSEHAT (PRD §5.3). Dini hari WITA, di luar jam klinik.
Schedule::command('satusehat:prune-archives')->dailyAt('02:30')->timezone('Asia/Makassar')->withoutOverlapping();

// Pencarian ulang IHS (S2-08). Tiap jam, karena jeda terpendek 1 jam; satu
// job per klinik, dan job yang masih berjalan tidak digandakan (ShouldBeUnique).
Schedule::command('satusehat:retry-ihs')->hourlyAt(15)->withoutOverlapping();

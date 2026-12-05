<?php

declare(strict_types=1);

use App\Support\Satusehat\MaskedName;

/*
| Pola penyamaran dari sandbox sungguhan (docs/satusehat-sandbox.md):
| "Ar** Pu**", "D** Al** Ba** Pr**", "TH** EL** PA** TE**", "CH** CH** YO** F**".
*/

it('mencocokkan nama yang diawali huruf-huruf yang terlihat di setiap kata', function (string $masked, string $typed) {
    expect(MaskedName::matches($masked, $typed))->toBeTrue();
})->with([
    'pola dasar' => ['Ar** Pu**', 'Ardianto Putra'],
    'huruf besar-kecil' => ['TH** EL** PA** TE**', 'theodore elisjah PAULUS teguh'],
    'gelar bertanda titik' => ['D** Al** Ba** Pr**', 'Dr. Alan Bagus Prasetya'],
    'satu huruf terlihat' => ['CH** CH** YO** F**', 'Chandra Christian Yohanes F'],
    'spasi berlebih' => ['Ar** Pu**', '  Ardianto    Putra '],
    'kata tanpa samaran harus sama persis' => ['Ar** Putra', 'Ardianto putra'],
]);

it('menolak nama yang tidak cocok', function (?string $masked, string $typed) {
    expect(MaskedName::matches($masked, $typed))->toBeFalse();
})->with([
    'huruf awal berbeda' => ['Ar** Pu**', 'Arman Budi'],
    // Lebih baik IHS tertunda daripada salah orang: gelar/nama tengah yang
    // dihilangkan petugas tidak dianggap cocok.
    'jumlah kata kurang' => ['D** Al** Ba** Pr**', 'Alan Bagus Prasetya'],
    'jumlah kata lebih' => ['Ar** Pu**', 'Ardianto Putra Pratama'],
    'urutan kata tertukar' => ['Ar** Pu**', 'Putra Ardianto'],
    'kata tanpa samaran berbeda' => ['Ar** Putra', 'Ardianto Putri'],
    'nama kosong' => ['Ar** Pu**', ''],
    'nama tersamar tidak ada' => [null, 'Ardianto Putra'],
    'nama tersamar kosong' => ['', 'Ardianto Putra'],
]);

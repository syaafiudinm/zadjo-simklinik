<?php

declare(strict_types=1);

namespace App\Support\Satusehat;

/**
 * Mencocokkan nama tersamar dari pencarian NIK SATUSEHAT ("Ar** Pu**") dengan
 * nama yang diketik petugas (S2-04).
 *
 * Kenapa perlu: pencarian NIK hanya mengembalikan nomor IHS, dan data sandbox
 * terbukti bisa menunjuk ke orang lain (docs/satusehat-sandbox.md). Memasang
 * IHS tanpa memeriksa apa pun berarti rekam medis kelak terkirim atas nama
 * orang yang salah. Nama tersamar adalah satu-satunya pembanding yang ada.
 *
 * Pola yang terlihat di sandbox: setiap kata dipertahankan 1–2 huruf awalnya
 * lalu `**` ("D** Al** Ba** Pr**" untuk "Dr. Alan Bagus Prasetya",
 * "TH** EL** PA** TE**"). Aturannya:
 *
 *  - jumlah kata harus sama — petugas yang menghilangkan gelar atau nama
 *    tengah TIDAK dianggap cocok; lebih baik tertunda daripada salah orang;
 *  - kata bertanda `*` cocok kalau kata ketikan diawali huruf yang terlihat;
 *    kata tanpa `*` harus sama persis;
 *  - tidak peka huruf besar; tanda baca diabaikan ("Dr." = "dr").
 *
 * Aturan yang sama dicerminkan di resources/js/Lib/maskedName.ts, tetapi hanya
 * sebagai petunjuk di layar. Keputusan memasang IHS selalu diambil di sini.
 */
final class MaskedName
{
    public static function matches(?string $masked, string $typed): bool
    {
        $maskedWords = self::words($masked ?? '', keepMask: true);
        $typedWords = self::words($typed, keepMask: false);

        if ($maskedWords === [] || count($maskedWords) !== count($typedWords)) {
            return false;
        }

        foreach ($maskedWords as $i => $word) {
            $hidden = str_contains($word, '*');
            $visible = self::normalize($hidden ? (string) strstr($word, '*', true) : $word);

            $ok = $hidden
                ? str_starts_with($typedWords[$i], $visible)
                : $typedWords[$i] === $visible;

            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function words(string $name, bool $keepMask): array
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];

        // Kata yang hanya berisi tanda baca ("-") bukan bagian nama. Kata
        // tersamar disimpan apa adanya; huruf terlihatnya dinormalkan nanti.
        return array_values(array_filter(
            array_map(fn (string $word) => $keepMask ? $word : self::normalize($word), $words),
            fn (string $word) => $word !== '' && ($keepMask ? preg_match('/[\p{L}\p{N}*]/u', $word) === 1 : true),
        ));
    }

    private static function normalize(string $word): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $word) ?? '');
    }
}

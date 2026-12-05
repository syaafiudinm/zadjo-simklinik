<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Enums\IhsPendingReason;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Hasil pencarian NIK di SATUSEHAT, dibawa browser dari langkah "Cari" ke
 * langkah "Simpan" (S2-04).
 *
 * Kenapa kuitansi terenkripsi, bukan disimpan di server:
 *  - pencarian dan penyimpanan harus request terpisah, supaya SATUSEHAT yang
 *    lambat tidak menahan tombol Simpan;
 *  - sebelum petugas menekan Simpan, pasien belum memberi persetujuan
 *    (FR-M1.8) — hasil pencarian tidak boleh mendarat di database atau cache;
 *  - nomor IHS tidak boleh datang dari isian browser: petugas (atau skrip)
 *    yang bisa mengirim IHS sembarang bisa menautkan rekam medis ke orang lain.
 *
 * Isinya dienkripsi dan diautentikasi dengan APP_KEY — kunci yang SAMA untuk
 * semua klinik. Karena itu kuitansi mengikat id klinik dan NIK-nya sendiri,
 * dan `open()` menolak kuitansi milik klinik lain atau NIK lain (S2-10).
 */
final readonly class NikLookupReceipt
{
    public const TTL_MINUTES = 30;

    /**
     * @param  IhsPendingReason|null  $pendingReason  null = ditemukan (ada nomor IHS)
     */
    public function __construct(
        public string $tenantId,
        public string $nik,
        public ?string $ihsNumber,
        public ?string $maskedName,
        public ?IhsPendingReason $pendingReason,
        public CarbonImmutable $checkedAt,
    ) {}

    public static function found(string $tenantId, string $nik, string $ihsNumber, ?string $maskedName): self
    {
        return new self($tenantId, $nik, $ihsNumber, $maskedName, null, CarbonImmutable::now());
    }

    public static function notFound(string $tenantId, string $nik, IhsPendingReason $reason): self
    {
        return new self($tenantId, $nik, null, null, $reason, CarbonImmutable::now());
    }

    public function seal(): string
    {
        return Crypt::encryptString(json_encode([
            't' => $this->tenantId,
            'n' => $this->nik,
            'i' => $this->ihsNumber,
            'm' => $this->maskedName,
            'r' => $this->pendingReason?->value,
            'c' => $this->checkedAt->getTimestamp(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Membuka kuitansi untuk klinik dan NIK ini. Null kalau rusak, kedaluwarsa,
     * atau diterbitkan untuk klinik / NIK lain.
     */
    public static function open(?string $sealed, string $tenantId, string $nik): ?self
    {
        if ($sealed === null || $sealed === '') {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($data) || ($data['t'] ?? null) !== $tenantId || ($data['n'] ?? null) !== $nik) {
            return null;
        }

        $checkedAt = CarbonImmutable::createFromTimestamp((int) ($data['c'] ?? 0));
        if ($checkedAt->addMinutes(self::TTL_MINUTES)->isPast()) {
            return null;
        }

        $ihs = is_string($data['i'] ?? null) ? $data['i'] : null;
        $reason = IhsPendingReason::tryFrom((string) ($data['r'] ?? ''));

        // Tepat salah satu: ditemukan (IHS) atau tidak (alasan).
        if (($ihs === null) === ($reason === null)) {
            return null;
        }

        return new self($tenantId, $nik, $ihs, is_string($data['m'] ?? null) ? $data['m'] : null, $reason, $checkedAt);
    }
}

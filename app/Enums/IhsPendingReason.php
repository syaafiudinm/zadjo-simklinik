<?php

declare(strict_types=1);

namespace App\Enums;

use App\Exceptions\SatusehatException;

/**
 * Kenapa pasien ber-NIK belum punya nomor IHS (FR-M1.3).
 *
 * Membedakan yang cukup dicoba ulang otomatis (S2-08) dari yang butuh mata
 * manusia: SATUSEHAT menjawab, tetapi jawabannya tidak bisa dipercaya
 * begitu saja untuk orang ini.
 */
enum IhsPendingReason: string
{
    /** Petugas menyimpan tanpa hasil pencarian (lookup gagal di browser, atau dilewati). */
    case NotChecked = 'not_checked';

    case NotFound = 'not_found';

    /** Gangguan sementara: tidak terjangkau, 5xx, atau jeda setelah token ditolak. */
    case Unreachable = 'unreachable';

    /** Kredensial belum diisi, ditolak, atau permintaan ditolak SATUSEHAT (4xx). */
    case IntegrationError = 'integration_error';

    /** Satu NIK, lebih dari satu nomor IHS aktif. */
    case Ambiguous = 'ambiguous';

    /** Nama tersamar dari SATUSEHAT tidak cocok dengan nama yang diketik. */
    case NameMismatch = 'name_mismatch';

    /** Nomor IHS hasil pencarian sudah terpasang di pasien lain klinik ini. */
    case IhsInUse = 'ihs_in_use';

    public static function fromException(SatusehatException $e): self
    {
        return match (true) {
            $e->reason === SatusehatException::AMBIGUOUS => self::Ambiguous,
            $e->isTransient() => self::Unreachable,
            default => self::IntegrationError,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::NotChecked => 'Belum dicari di SATUSEHAT',
            self::NotFound => 'Tidak ditemukan di SATUSEHAT',
            self::Unreachable => 'SATUSEHAT tidak terjangkau saat pendaftaran',
            self::IntegrationError => 'Koneksi SATUSEHAT klinik bermasalah',
            self::Ambiguous => 'NIK terhubung ke lebih dari satu nomor IHS',
            self::NameMismatch => 'Nama tidak cocok dengan data SATUSEHAT',
            self::IhsInUse => 'Nomor IHS sudah dipakai pasien lain',
        };
    }

    /** Pencarian ulang otomatis tidak akan menyelesaikannya; perlu ditinjau petugas rekam medis. */
    public function needsReview(): bool
    {
        return in_array($this, [self::Ambiguous, self::NameMismatch, self::IhsInUse], true);
    }
}

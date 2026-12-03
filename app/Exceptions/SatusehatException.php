<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Kegagalan berbicara dengan SATUSEHAT, dengan penyebab yang bisa
 * ditindaklanjuti petugas (AC M0: "bukan 'terjadi kesalahan'").
 *
 * `reason` dipakai kode untuk memutuskan langkah berikutnya — misalnya
 * pendaftaran pasien tetap jalan sebagai `ihs_pending` kalau SATUSEHAT tidak
 * terjangkau, tetapi menampilkan arahan ke Pengaturan kalau kredensialnya ditolak.
 */
class SatusehatException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const INVALID_CREDENTIALS = 'invalid_credentials';

    public const BACKING_OFF = 'backing_off';

    public const UNREACHABLE = 'unreachable';

    public const UNAVAILABLE = 'unavailable';

    public const NOT_FOUND = 'not_found';

    public const REJECTED = 'rejected';

    public const AMBIGUOUS = 'ambiguous';

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $detail = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    public static function notConfigured(): self
    {
        return new self(self::NOT_CONFIGURED, 'Kredensial SATUSEHAT klinik ini belum diisi. Admin klinik dapat mengisinya di Pengaturan → SATUSEHAT.');
    }

    public static function invalidCredentials(?string $detail = null): self
    {
        return new self(self::INVALID_CREDENTIALS, 'SATUSEHAT menolak Client ID atau Client Secret. Periksa kembali kode akses API di portal SATUSEHAT, lalu simpan ulang di Pengaturan → SATUSEHAT.', 401, $detail);
    }

    public static function backingOff(int $seconds): self
    {
        return new self(self::BACKING_OFF, "Percobaan masuk ke SATUSEHAT baru saja gagal. SATUSEHAT hanya mengizinkan satu percobaan per menit setelah gagal — coba lagi dalam {$seconds} detik.");
    }

    public static function unreachable(?Throwable $previous = null): self
    {
        return new self(self::UNREACHABLE, 'SATUSEHAT tidak dapat dihubungi (koneksi gagal atau melewati batas waktu). Data tetap tersimpan dan akan dikirim ulang otomatis.', previous: $previous);
    }

    public static function unavailable(int $status, ?string $detail = null): self
    {
        return new self(self::UNAVAILABLE, "SATUSEHAT sedang bermasalah (HTTP {$status}). Data tetap tersimpan dan akan dikirim ulang otomatis.", $status, $detail);
    }

    public static function notFound(string $what, ?string $detail = null): self
    {
        return new self(self::NOT_FOUND, "{$what} tidak ditemukan di SATUSEHAT.", 404, $detail);
    }

    public static function rejected(int $status, ?string $detail = null): self
    {
        $message = "SATUSEHAT menolak permintaan (HTTP {$status})";

        return new self(self::REJECTED, $detail ? "{$message}: {$detail}" : "{$message}.", $status, $detail);
    }

    /**
     * Satu NIK terhubung ke lebih dari satu nomor IHS aktif. Tidak pernah
     * dipilih salah satunya: salah pilih berarti rekam medis terkirim atas
     * nama orang lain.
     *
     * @param  list<string>  $ihsNumbers
     */
    public static function ambiguous(array $ihsNumbers): self
    {
        return new self(self::AMBIGUOUS, 'NIK ini terhubung ke lebih dari satu nomor IHS aktif di SATUSEHAT ('.implode(', ', $ihsNumbers).'). Pasien disimpan sebagai IHS tertunda dan perlu ditinjau petugas rekam medis.', detail: implode(', ', $ihsNumbers));
    }

    /** Penyebab sementara — layak dicoba ulang otomatis. */
    public function isTransient(): bool
    {
        return in_array($this->reason, [self::UNREACHABLE, self::UNAVAILABLE, self::BACKING_OFF], true);
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Satusehat;

use App\Exceptions\SatusehatException;
use App\Models\SatusehatCredential;

/**
 * "Uji koneksi" di Pengaturan → SATUSEHAT (FR-M0.3 langkah 1).
 *
 * Membaca `Organization/{organization_id}` dengan token kredensial itu. Satu
 * panggilan membuktikan tiga hal sekaligus: SATUSEHAT terjangkau, Client
 * ID/Secret diterima, dan Organization ID terbaca dengan kredensial tersebut.
 *
 * Token yang sudah tersimpan dipakai ulang, bukan dipaksa baru: SATUSEHAT
 * memblokir permintaan token yang terlalu sering. Kalau token itu sudah tidak
 * berlaku, klien memperbaruinya sendiri saat dijawab 401.
 */
final class SatusehatConnectionTester
{
    public function __construct(private readonly SatusehatTokenProvider $tokens) {}

    public function test(SatusehatCredential $credential): SatusehatConnectionResult
    {
        $client = (new SatusehatClient($credential, $this->tokens))->interactive();

        try {
            $organization = $client->read('Organization', $credential->organization_id, "Organization ID {$credential->organization_id}");
            $result = SatusehatConnectionResult::success($organization['name'] ?? null);
        } catch (SatusehatException $e) {
            $result = SatusehatConnectionResult::failure($this->explain($e, $credential), $e->reason);
        }

        // Tiruan menerima kredensial apa pun. Hasil "berhasil" darinya tidak
        // membuktikan apa-apa tentang kredensial sungguhan — katakan itu.
        if (config('satusehat.fake')) {
            $result = $result->fromFake();
        }

        $credential->forceFill([
            'last_checked_at' => now(),
            'last_error' => $result->ok ? null : $result->message,
            // Gangguan sementara tidak mencabut status terverifikasi
            // sebelumnya: SATUSEHAT yang down bukan bukti kredensialnya salah.
            'verified_at' => $result->ok ? now() : ($result->transient ? $credential->verified_at : null),
        ])->save();

        return $result;
    }

    private function explain(SatusehatException $e, SatusehatCredential $credential): string
    {
        return match ($e->reason) {
            SatusehatException::NOT_FOUND => "Kredensial diterima, tetapi Organization ID {$credential->organization_id} tidak ditemukan. Salin ulang Organization ID dari menu Kode Akses API di portal SATUSEHAT.",
            SatusehatException::REJECTED => in_array($e->status, [403], true)
                ? "Kredensial diterima, tetapi Organization ID {$credential->organization_id} tidak dapat dibaca dengannya. Pastikan Organization ID dan Client ID berasal dari institusi yang sama."
                : $e->getMessage(),
            default => $e->getMessage(),
        };
    }
}

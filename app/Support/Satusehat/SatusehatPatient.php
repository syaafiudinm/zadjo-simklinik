<?php

declare(strict_types=1);

namespace App\Support\Satusehat;

/**
 * Pasien hasil pencarian SATUSEHAT.
 *
 * Terverifikasi di sandbox (docs/satusehat-sandbox.md): pencarian NIK hanya
 * mengembalikan nomor IHS dan nama yang DISAMARKAN ("Ar** Pu**"), tanpa
 * tanggal lahir, jenis kelamin, atau alamat. `maskedName` hanya untuk
 * membantu petugas mengonfirmasi orangnya — tidak pernah disimpan sebagai
 * nama pasien. Field lain dibaca kalau suatu saat dikirim, tetapi alur
 * pendaftaran tidak bergantung padanya.
 */
final readonly class SatusehatPatient
{
    public function __construct(
        public string $ihsNumber,
        public ?string $maskedName,
        public ?string $gender,
        public ?string $birthDate,
        public ?string $address,
    ) {}

    /**
     * Rekam IHS yang sah: aktif dan membawa identifier `ihs-number`.
     *
     * Satu NIK di SATUSEHAT bisa mengembalikan banyak resource Patient —
     * di sandbox, satu NIK uji mengembalikan 12 — tetapi hanya satu yang
     * merupakan rekam IHS; sisanya ber-id UUID, `active` kosong, dan hanya
     * membawa identifier NIK.
     *
     * @param  array<string, mixed>  $resource
     */
    public static function ihsNumberOf(array $resource): ?string
    {
        if (($resource['resourceType'] ?? null) !== 'Patient' || ($resource['active'] ?? null) !== true) {
            return null;
        }

        foreach ((array) ($resource['identifier'] ?? []) as $identifier) {
            if (($identifier['system'] ?? null) === SatusehatClient::IHS_SYSTEM && is_string($identifier['value'] ?? null) && $identifier['value'] !== '') {
                return $identifier['value'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $resource */
    public static function fromResource(array $resource): self
    {
        $ihs = self::ihsNumberOf($resource) ?? throw new \InvalidArgumentException('Resource ini bukan rekam IHS yang aktif.');

        $name = collect((array) ($resource['name'] ?? []))
            ->map(fn ($name) => is_array($name) ? ($name['text'] ?? trim(implode(' ', [...(array) ($name['given'] ?? []), $name['family'] ?? '']))) : null)
            ->filter()
            ->first();

        $address = collect((array) ($resource['address'] ?? []))
            ->map(fn ($address) => is_array($address) ? trim(implode(', ', array_filter([
                implode(' ', (array) ($address['line'] ?? [])),
                $address['city'] ?? null,
            ]))) : null)
            ->filter()
            ->first();

        return new self(
            $ihs,
            $name,
            in_array($resource['gender'] ?? null, ['male', 'female'], true) ? $resource['gender'] : null,
            is_string($resource['birthDate'] ?? null) ? $resource['birthDate'] : null,
            $address ?: null,
        );
    }
}

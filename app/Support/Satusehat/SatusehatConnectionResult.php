<?php

declare(strict_types=1);

namespace App\Support\Satusehat;

use App\Exceptions\SatusehatException;

final readonly class SatusehatConnectionResult
{
    private function __construct(
        public bool $ok,
        public string $message,
        public ?string $reason,
        public bool $transient,
    ) {}

    public static function success(?string $organizationName): self
    {
        $suffix = $organizationName ? " Organisasi: {$organizationName}." : '';

        return new self(true, 'Terhubung ke SATUSEHAT. Kredensial dan Organization ID valid.'.$suffix, null, false);
    }

    /** Hasil dari SATUSEHAT tiruan: tidak pernah dianggap verifikasi kredensial sungguhan. */
    public function fromFake(): self
    {
        return new self(
            $this->ok,
            '[MODE TIRUAN — bukan SATUSEHAT sungguhan] '.$this->message.' Set SATUSEHAT_FAKE=false di .env untuk menguji kredensial ke sandbox.',
            $this->reason,
            $this->transient,
        );
    }

    public static function failure(string $message, string $reason): self
    {
        $transient = in_array($reason, [SatusehatException::UNREACHABLE, SatusehatException::UNAVAILABLE, SatusehatException::BACKING_OFF], true);

        return new self(false, $message, $reason, $transient);
    }
}

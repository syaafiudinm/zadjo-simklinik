<?php

declare(strict_types=1);

namespace App\Enums;

/** FR-M0.5 — environment SATUSEHAT per klinik. */
enum SatusehatEnvironment: string
{
    case Staging = 'staging';
    case Production = 'production';

    public static function default(): self
    {
        return self::from(config('satusehat.default_environment'));
    }

    public function label(): string
    {
        return match ($this) {
            self::Staging => 'Sandbox (staging)',
            self::Production => 'Production',
        };
    }

    public function oauthUrl(): string
    {
        return rtrim((string) config("satusehat.environments.{$this->value}.oauth_url"), '/');
    }

    public function fhirUrl(): string
    {
        return rtrim((string) config("satusehat.environments.{$this->value}.fhir_url"), '/');
    }
}

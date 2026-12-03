<?php

declare(strict_types=1);

namespace App\Support\Patients;

use App\Models\Tenant;
use App\Support\Sequence;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Nomor rekam medis otomatis dengan format per klinik (FR-M1.5).
 *
 * Format dari `tenant_settings.patient.mrn_format`. Token yang dikenal:
 *
 *   {YYYY}   tahun empat digit       {YY}  tahun dua digit
 *   {SEQ:n}  nomor urut, n digit dengan nol di depan (3–10). Wajib ada.
 *
 * Kalau format memuat tahun, nomor urut mulai lagi dari 1 setiap tahun —
 * menurut kalender jam dinding klinik, bukan UTC server. Nomor yang melebihi
 * n digit tetap ditulis utuh, tidak dipotong.
 */
final class MedicalRecordNumberGenerator
{
    public const DEFAULT_FORMAT = 'RM-{YYYY}-{SEQ:5}';

    private const SEQUENCE_TOKEN = '/\{SEQ:(\d{1,2})\}/';

    public function __construct(private readonly Sequence $sequence) {}

    public function next(?CarbonImmutable $at = null): string
    {
        /** @var Tenant $tenant */
        $tenant = tenant();
        $format = (string) $tenant->setting('patient.mrn_format', self::DEFAULT_FORMAT);
        self::assertValidFormat($format);

        $now = ($at ?? CarbonImmutable::now())->setTimezone($tenant->timezone());
        $yearly = str_contains($format, '{YYYY}') || str_contains($format, '{YY}');
        $number = $this->sequence->next($yearly ? "mrn:{$now->year}" : 'mrn');

        return preg_replace_callback(
            self::SEQUENCE_TOKEN,
            fn (array $match) => str_pad((string) $number, (int) $match[1], '0', STR_PAD_LEFT),
            strtr($format, ['{YYYY}' => $now->format('Y'), '{YY}' => $now->format('y')]),
        );
    }

    public static function assertValidFormat(string $format): void
    {
        if (preg_match_all(self::SEQUENCE_TOKEN, $format, $matches) !== 1) {
            throw new InvalidArgumentException('Format nomor rekam medis wajib memuat tepat satu {SEQ:n}.');
        }

        $digits = (int) $matches[1][0];
        if ($digits < 3 || $digits > 10) {
            throw new InvalidArgumentException('Panjang nomor urut {SEQ:n} harus 3 sampai 10 digit.');
        }

        $rendered = strtr(preg_replace(self::SEQUENCE_TOKEN, str_repeat('0', $digits), $format), ['{YYYY}' => '2026', '{YY}' => '26']);
        if (mb_strlen($rendered) > 32 || str_contains($rendered, '{')) {
            throw new InvalidArgumentException('Format nomor rekam medis memuat token yang tidak dikenal atau lebih dari 32 karakter.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IdentityStatus;
use App\Enums\IhsPendingReason;
use App\Enums\Sex;
use App\Support\Patients\MedicalRecordNumberGenerator;
use App\Support\Patients\Nik;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * Pasien klinik (M1). Data klinis: tidak bisa dihapus, hanya diamandemen
 * dengan alasan (ClinicalModel).
 *
 * Invarian identitas dijaga di model, bukan hanya di form, supaya jalur lain
 * (job retry IHS, impor, tinker) tidak bisa menyimpan keadaan yang mustahil:
 *
 *  - NIK yang ada selalu berstruktur valid (FR-M1.1);
 *  - `verified` selalu punya nomor IHS;
 *  - `temporary` tidak punya NIK dan wajib punya alasan (FR-M1.4).
 *
 * @property string $id
 * @property string $medical_record_number
 * @property string|null $nik
 * @property IdentityStatus $identity_status
 * @property string|null $ihs_number
 * @property \Carbon\Carbon|null $ihs_checked_at
 * @property int $ihs_attempts
 * @property IhsPendingReason|null $ihs_pending_reason
 * @property string|null $temporary_reason
 * @property string $name
 * @property \Carbon\Carbon $birth_date
 * @property Sex $sex
 * @property string|null $mother_name
 * @property string|null $address
 * @property string|null $phone
 */
class Patient extends ClinicalModel
{
    /** @use HasFactory<PatientFactory> */
    use HasFactory;

    use HasUuids;

    protected $fillable = [
        'nik', 'identity_status', 'ihs_number', 'temporary_reason',
        'name', 'birth_date', 'sex', 'mother_name', 'address', 'phone',
    ];

    protected function casts(): array
    {
        return [
            'identity_status' => IdentityStatus::class,
            'ihs_pending_reason' => IhsPendingReason::class,
            'sex' => Sex::class,
            'birth_date' => 'date',
            'ihs_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $patient): void {
            $patient->medical_record_number ??= app(MedicalRecordNumberGenerator::class)->next();
        });

        static::saving(function (self $patient): void {
            $patient->nik = $patient->nik !== null ? (preg_replace('/\s+/', '', $patient->nik) ?: null) : null;

            if ($patient->nik !== null) {
                Nik::parse($patient->nik);
            }

            // Alasan tertunda hanya bermakna selama masih tertunda; begitu
            // IHS terpasang atau identitasnya sementara, alasan lama dibuang.
            if ($patient->identity_status !== IdentityStatus::IhsPending) {
                $patient->ihs_pending_reason = null;
            }

            $patient->assertIdentityIsConsistent();
        });
    }

    private function assertIdentityIsConsistent(): void
    {
        $problem = match ($this->identity_status) {
            IdentityStatus::Verified => blank($this->ihs_number)
                ? 'Pasien terverifikasi wajib punya nomor IHS.' : null,
            IdentityStatus::Temporary => $this->nik !== null || blank($this->temporary_reason)
                ? 'Identitas sementara hanya untuk pasien tanpa NIK, dan alasannya wajib diisi.' : null,
            IdentityStatus::IhsPending => $this->nik === null
                ? 'Status IHS tertunda membutuhkan NIK untuk dicari ulang.' : null,
            null => 'Status identitas pasien wajib diisi.',
        };

        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
    }

    /** @return HasMany<PatientConsent, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(PatientConsent::class);
    }

    /**
     * Label di jejak audit: nomor rekam medis saja, tanpa nama. Halaman log
     * audit dibaca admin klinik, yang tidak berhak atas rekam medis (keputusan #9).
     */
    public function auditLabel(): string
    {
        return 'Pasien '.$this->medical_record_number;
    }

    /** @return list<string> */
    public function auditExcludedAttributes(): array
    {
        return [...parent::auditExcludedAttributes(), 'ihs_checked_at', 'ihs_attempts'];
    }

    protected static function newFactory(): PatientFactory
    {
        return PatientFactory::new();
    }
}

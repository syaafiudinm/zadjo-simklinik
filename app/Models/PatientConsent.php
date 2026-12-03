<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConsentMethod;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Persetujuan pasien (FR-M1.8). Append-only: user MySQL runtime hanya
 * berhak SELECT dan INSERT. Perubahan persetujuan adalah baris baru.
 *
 * @property int $id
 * @property string $patient_id
 * @property string $text_version
 * @property ConsentMethod $method
 * @property int|null $recorded_by
 * @property \Carbon\Carbon $recorded_at
 */
class PatientConsent extends ClinicalModel
{
    public const UPDATED_AT = null;

    protected $fillable = ['text_version', 'method', 'recorded_by', 'recorded_at'];

    protected function casts(): array
    {
        return [
            'method' => ConsentMethod::class,
            'recorded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function auditLabel(): string
    {
        return 'Persetujuan #'.$this->id;
    }
}

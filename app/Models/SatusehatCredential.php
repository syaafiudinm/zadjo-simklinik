<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SatusehatEnvironment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Kredensial SATUSEHAT satu klinik untuk satu environment.
 *
 * Dibaca HANYA lewat relasi tenant yang sedang aktif
 * (`tenant()->satusehatCredential()`), tidak pernah dengan query bebas: satu
 * `SatusehatCredential::first()` yang salah tempat berarti data pasien klinik A
 * terkirim dengan identitas organisasi klinik B — risiko kritis PRD §12.
 *
 * @property int $id
 * @property string $tenant_id
 * @property SatusehatEnvironment $environment
 * @property string $organization_id
 * @property string $client_id
 * @property string $client_secret
 * @property \Carbon\Carbon|null $verified_at
 * @property \Carbon\Carbon|null $last_checked_at
 * @property string|null $last_error
 */
class SatusehatCredential extends Model
{
    use CentralConnection;

    protected $fillable = ['environment', 'organization_id', 'client_id', 'client_secret'];

    protected $hidden = ['client_secret'];

    protected function casts(): array
    {
        return [
            'environment' => SatusehatEnvironment::class,
            'client_secret' => 'encrypted',
            'verified_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function auditLabel(): string
    {
        return 'Kredensial SATUSEHAT ('.$this->environment->label().')';
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /** Client ID untuk ditampilkan: cukup untuk mengenali, tidak cukup untuk dipakai. */
    public function maskedClientId(): string
    {
        $length = mb_strlen($this->client_id);

        return $length <= 4 ? str_repeat('•', $length) : str_repeat('•', min(8, $length - 4)).mb_substr($this->client_id, -4);
    }
}

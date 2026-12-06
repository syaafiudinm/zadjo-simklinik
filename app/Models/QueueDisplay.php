<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Layar ruang tunggu (S2-09). Dibuka TV tanpa login staf, lewat token di URL.
 *
 * Token hanya ada di tangan admin klinik dan di bookmark TV; database
 * menyimpan hash-nya, jadi salinan database atau log query tidak membuka
 * display mana pun. Token dicari di database klinik yang sedang aktif
 * (dari subdomain) — token klinik A yang dibuka di subdomain klinik B tidak
 * ditemukan sama sekali.
 *
 * @property int $id
 * @property string $name
 * @property list<int>|null $polyclinic_ids
 * @property \Carbon\Carbon|null $last_seen_at
 * @property \Carbon\Carbon|null $revoked_at
 */
class QueueDisplay extends Model
{
    use Auditable;

    /** Jeda minimum antar pembaruan `last_seen_at`; display memanggil tiap 2 detik. */
    private const SEEN_RESOLUTION_SECONDS = 60;

    protected $fillable = ['name', 'polyclinic_ids'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'polyclinic_ids' => 'array',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @param  list<int>|null  $polyclinicIds  null = semua poli aktif
     * @return array{0: self, 1: string} display dan token utuhnya (satu-satunya kesempatan melihatnya)
     */
    public static function issue(string $name, ?array $polyclinicIds, Authenticatable $by): array
    {
        $token = Str::random(48);

        $display = new self(['name' => $name, 'polyclinic_ids' => $polyclinicIds]);
        $display->forceFill(['token_hash' => self::hash($token), 'created_by' => $by->getAuthIdentifier()]);
        $display->save();

        return [$display, $token];
    }

    /** Display aktif untuk token ini di klinik yang sedang aktif, atau null. */
    public static function findByToken(string $token): ?self
    {
        return self::query()->active()->where('token_hash', self::hash($token))->first();
    }

    public function revoke(Authenticatable $by): void
    {
        $this->forceFill(['revoked_at' => now(), 'revoked_by' => $by->getAuthIdentifier()])->save();
    }

    /** Dicatat paling sering sekali per menit, tanpa jejak audit. */
    public function markSeen(): void
    {
        if ($this->last_seen_at !== null && $this->last_seen_at->gt(now()->subSeconds(self::SEEN_RESOLUTION_SECONDS))) {
            return;
        }

        self::query()->whereKey($this->getKey())->update(['last_seen_at' => now()]);
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return list<string> */
    public function auditExcludedAttributes(): array
    {
        return ['created_at', 'updated_at', 'token_hash', 'last_seen_at'];
    }

    public function auditLabel(): string
    {
        return 'Display '.$this->name;
    }
}

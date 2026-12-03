<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VendorActivity;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Satu baris jejak tindakan operator vendor. Ditulis hanya lewat
 * App\Support\Audit\VendorActivityLogger.
 *
 * Append-only di level model saja. Berbeda dengan `audit_logs` klinik, user
 * MySQL pusat masih memegang hak penuh atas database pusat, jadi query mentah
 * tetap bisa mengubahnya — lihat ARCHITECTURE.md §20.
 *
 * @property VendorActivity $event
 * @property array<string, mixed>|null $context
 */
class VendorActivityLog extends Model
{
    use CentralConnection;

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'event' => VendorActivity::class,
            'context' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Jejak aktivitas vendor tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Jejak aktivitas vendor tidak boleh dihapus.'));
    }
}

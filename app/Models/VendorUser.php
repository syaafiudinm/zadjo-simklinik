<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Operator vendor yang masuk ke panel admin (`admin.<domain>`).
 *
 * Bukan User klinik dan tidak pernah bisa menjadi User klinik: tabelnya di
 * database pusat, guard-nya `vendor`, dan koneksinya selalu pusat walaupun
 * dipanggil dari dalam konteks tenant.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property \Carbon\Carbon|null $last_login_at
 */
class VendorUser extends Authenticatable
{
    use CentralConnection;

    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password'];

    /**
     * Tanpa kolom remember_token: panel vendor tidak punya "ingat saya".
     * Mengosongkan nama kolom membuat guard tidak pernah mencoba menulisnya.
     */
    protected $rememberTokenName = '';

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'last_login_at' => 'datetime',
        ];
    }

    public function label(): string
    {
        return "{$this->name} <{$this->email}>";
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu panggilan ke SATUSEHAT, tersimpan di database klinik. Ditulis hanya
 * oleh App\Support\Satusehat\SatusehatClient.
 *
 * @property \Carbon\Carbon $occurred_at
 * @property string $method
 * @property string|null $resource_type
 * @property string $url
 * @property int|null $http_status
 * @property string $outcome
 */
class SatusehatPayloadArchive extends Model
{
    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'request_body' => 'array',
            'response_body' => 'array',
            'response_summary' => 'array',
        ];
    }
}
